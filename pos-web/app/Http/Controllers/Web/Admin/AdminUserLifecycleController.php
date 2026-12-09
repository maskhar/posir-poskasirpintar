<?php

namespace App\Http\Controllers\Web\Admin;

use App\Actions\Admin\DeleteUserPermanently;
use App\Actions\Admin\SetSuperadmin;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Models\UserLifecyclePurge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Support\Config;

class AdminUserLifecycleController extends Controller
{
    public function deletionImpact(Request $request, User $user, DeleteUserPermanently $delete): JsonResponse
    {
        $this->assertDestructiveEnabled();

        return response()->json($delete->impact($user, $request->user()));
    }

    public function deletePermanently(Request $request, User $user, DeleteUserPermanently $delete): RedirectResponse
    {
        $this->assertDestructiveEnabled();
        $data = $request->validate([
            'confirmation_email' => ['required', 'email', 'max:255'],
            'confirmation_phrase' => ['required', 'string', 'max:80'],
            'impact_fingerprint' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'backup_reference' => ['required', 'string', 'min:8', 'max:255'],
            'acknowledge_irreversible' => ['required', 'accepted'],
        ]);

        $impact = $delete->impact($user, $request->user());
        abort_if($impact['blocked_reason'] !== null, 422, $impact['blocked_reason']);
        $purge = $delete->handle($user, $request->user(), $data);

        return redirect()->route('admin.users.index')->with([
            $purge->status === 'complete' ? 'success' : 'error' => $purge->status === 'complete'
                ? "Akun dan data terkait berhasil dihapus permanen. {$purge->stores_deleted} toko dan {$purge->users_deleted} akun terhapus."
                : "Akun dan data database terhapus; pembersihan storage tertunda. Purge ID: {$purge->id}",
        ]);
    }

    public function retryPurge(Request $request, UserLifecyclePurge $purge, DeleteUserPermanently $delete): RedirectResponse
    {
        $this->assertDestructiveEnabled();
        $request->validate(['password' => ['required', 'string']]);
        $actor = User::query()->findOrFail($request->user()->id);
        abort_unless($actor->isActive() && $actor->isSuperadmin(), 403);
        if (! Hash::check((string) $request->input('password'), (string) $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Password Superadmin saat ini tidak cocok.']);
        }

        $delete->cleanup($purge);
        $purge->refresh();

        return back()->with($purge->status === 'complete' ? 'success' : 'error', $purge->status === 'complete'
            ? 'Pembersihan storage akun selesai.'
            : 'Pembersihan storage masih tertunda. Periksa akses storage lalu coba lagi.');
    }

    private function assertDestructiveEnabled(): void
    {
        abort_unless((bool) config('store_lifecycle.destructive_enabled', false), 503,
            'Aksi destruktif dinonaktifkan. Verifikasi backup dan aktifkan melalui konfigurasi deployment terlebih dahulu.');
    }

    public function setStatus(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $actor = $request->user();

        if (! $data['active'] && $user->is($actor)) {
            return back()->with('error', 'Akun sendiri tidak bisa dinonaktifkan dari sini.');
        }

        $error = DB::transaction(function () use ($user, $data, $actor): ?string {
            if (! $data['active']) {
                // Semua perubahan status Superadmin mengunci row role platform
                // yang sama. Ini menserialisasi pemeriksaan + penonaktifan,
                // sehingga dua request silang tidak dapat menonaktifkan dua
                // Superadmin aktif secara bersamaan.
                $roleModel = Config::roleModel();
                $roleQuery = $roleModel::query()
                    ->where('name', User::SUPERADMIN_ROLE)
                    ->where('guard_name', 'web');

                if (DB::connection()->getDriverName() === 'sqlite') {
                    // SQLite mengabaikan FOR UPDATE. Ambil reserved write lock
                    // lewat no-op UPDATE sebelum membaca row role atau jumlah Superadmin.
                    DB::table((new $roleModel)->getTable())
                        ->where('name', User::SUPERADMIN_ROLE)
                        ->where('guard_name', 'web')
                        ->update(['name' => DB::raw('name')]);
                    $role = $roleQuery->firstOrFail();
                } else {
                    $role = $roleQuery->lockForUpdate()->firstOrFail();
                }

                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $isSuperadmin = DB::table(Config::modelHasRolesTable())
                    ->where('role_id', $role->getKey())
                    ->where('model_type', $lockedUser->getMorphClass())
                    ->where(Config::morphKey(), $lockedUser->getKey())
                    ->where(Config::teamForeignKey(), SetSuperadmin::PLATFORM_TEAM)
                    ->exists();

                if ($lockedUser->is($actor)) {
                    return 'Akun sendiri tidak bisa dinonaktifkan dari sini.';
                }

                if ($isSuperadmin) {
                    $anotherActiveSuperadmin = DB::table(Config::modelHasRolesTable().' as assignments')
                        ->join('users', 'users.id', '=', 'assignments.'.Config::morphKey())
                        ->where('assignments.role_id', $role->getKey())
                        ->where('assignments.model_type', $lockedUser->getMorphClass())
                        ->where('assignments.'.Config::teamForeignKey(), SetSuperadmin::PLATFORM_TEAM)
                        ->where('users.id', '<>', $lockedUser->id)
                        ->whereNull('users.deactivated_at')
                        ->exists();

                    if (! $anotherActiveSuperadmin) {
                        return 'Superadmin terakhir tidak bisa dinonaktifkan.';
                    }
                }

                if (Store::query()->where('owner_id', $lockedUser->id)->whereNull('archived_at')->exists()) {
                    return 'Owner masih memiliki toko aktif. Alihkan kepemilikan atau arsipkan toko terlebih dahulu.';
                }

                if ($lockedUser->stores()->whereNull('stores.archived_at')->exists()) {
                    return 'Pengguna masih menjadi anggota toko. Hapus akses ke semua toko terlebih dahulu.';
                }
            } else {
                $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            }

            $lockedUser->forceFill([
                'deactivated_at' => $data['active'] ? null : now(),
                'deactivated_by' => $data['active'] ? null : $actor->id,
            ])->save();

            if (! $data['active']) {
                $lockedUser->tokens()->delete();
                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
            }

            return null;
        });

        if ($error !== null) {
            return back()->with('error', $error);
        }

        return back()->with('success', $data['active']
            ? "Akun {$user->name} diaktifkan kembali."
            : "Akun {$user->name} dinonaktifkan.");
    }

    public function sendPasswordReset(Request $request, User $user): RedirectResponse
    {
        if (! $user->isActive()) {
            return back()->with('error', 'Aktifkan akun sebelum mengirim tautan reset password.');
        }

        $mailer = (string) config('mail.default');
        $smtp = config("mail.mailers.{$mailer}", []);
        $fromAddress = config('mail.from.address');
        if ($mailer !== 'smtp'
            || blank($smtp['host'] ?? null)
            || blank($smtp['port'] ?? null)
            || blank($fromAddress)
            || (filled($smtp['username'] ?? null) && blank($smtp['password'] ?? null))) {
            return back()->with('error', 'Email reset password belum aktif. Konfigurasikan SMTP dan alamat pengirim terlebih dahulu.');
        }

        try {
            $status = Password::sendResetLink(['email' => $user->email]);
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('error', 'Email reset password gagal dikirim. Periksa konfigurasi SMTP atau coba lagi.');
        }

        return back()->with($status === Password::RESET_LINK_SENT ? 'success' : 'error',
            $status === Password::RESET_LINK_SENT
                ? "Permintaan tautan reset dikirim ke penyedia email untuk {$user->email}."
                : 'Tautan reset tidak dapat dikirim. Periksa konfigurasi email atau batas pengiriman.');
    }

    public function setTemporaryPassword(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::min(12)],
        ]);
        $actor = $request->user();

        if ($user->is($actor)) {
            return back()->with('error', 'Password sendiri harus diubah melalui menu Ubah password.');
        }

        $updated = DB::transaction(function () use ($actor, $user, $data): bool {
            $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            if (! $lockedActor->password || ! Hash::check($data['current_password'], $lockedActor->password)) {
                throw ValidationException::withMessages([
                    'current_password' => 'Password Superadmin saat ini tidak sesuai.',
                ]);
            }

            $target = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $target->isActive()) {
                return false;
            }

            $target->forceFill([
                'password' => Hash::make($data['password']),
                'must_change_password' => true,
                'remember_token' => str()->random(60),
            ])->save();
            $target->tokens()->delete();
            DB::table('sessions')->where('user_id', $target->id)->delete();

            return true;
        });

        if (! $updated) {
            return back()->with('error', 'Akun nonaktif harus diaktifkan sebelum password sementara ditetapkan.');
        }

        return back()->with('success', "Password sementara ditetapkan untuk {$user->email}. Kirim melalui saluran aman; pengguna wajib menggantinya setelah login.");
    }
}
