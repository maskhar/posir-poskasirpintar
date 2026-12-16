<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StoreMemberController extends Controller
{
    public function index(Request $request): Response
    {
        $store = $this->currentStore();
        $this->authorize('manageMembers', $store);

        return Inertia::render('Store/Members', [
            'store' => ['id' => $store->id, 'name' => $store->name],
            'edit_member_id' => $request->integer('edit'),
            'members' => $store->users()->orderBy('users.name')->get()->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->avatar_path
                    ? route('store.members.photo', $user->id)
                    : $user->avatar_url,
                'role' => $user->pivot->role,
                'is_owner' => (int) $user->id === (int) $store->owner_id,
                'can_edit' => in_array($user->pivot->role, ['cashier', 'employee'], true)
                    && $user->isActive()
                    && ! $user->isSuperadmin()
                    && ! $this->hasAnotherActiveStore($user, $store),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $store = $this->currentStore();
        $this->authorize('manageMembers', $store);

        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $requestedRole = $request->input('role', 'cashier');
        $memberLabel = $requestedRole === 'employee' ? 'Karyawan' : 'Kasir';

        $validated = $request->validate(
            [
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required', 'string', 'email:rfc', 'max:255'],
                'password' => ['nullable', 'string', 'min:12', 'confirmed'],
                'role' => ['sometimes', 'string', 'in:cashier,employee'],
            ],
            [],
            [
                'name' => 'nama '.$memberLabel,
                'email' => 'email',
                'password' => 'password awal',
            ],
        );

        $role = $validated['role'] ?? 'cashier';
        $created = DB::transaction(function () use ($store, $validated, $role, $memberLabel): bool {
            // Serialize invitation with another owner inviting the same user.
            $lockedStore = Store::query()->whereKey($store->id)->whereNull('archived_at')
                ->lockForUpdate()->firstOrFail();
            $this->authorize('manageMembers', $lockedStore);
            $member = User::query()->whereRaw('LOWER(email) = ?', [$validated['email']])
                ->lockForUpdate()->first();
            $created = $member === null;
            if ($member) {
                if (! $member->isActive() || $member->isSuperadmin()
                    || $member->email_verified_at === null) {
                    throw ValidationException::withMessages([
                        'email' => 'Akun sudah ada tetapi belum aktif/terverifikasi atau merupakan akun platform.',
                    ]);
                }
                if (filled($validated['password'] ?? null)) {
                    throw ValidationException::withMessages([
                        'password' => 'Akun ini sudah ada. Jangan ubah password lewat undangan; Kasir memakai login miliknya sendiri.',
                    ]);
                }
                if ($member->stores()->whereKey($lockedStore->id)->exists()
                    || $member->stores()->wherePivotIn('role', ['cashier', 'employee'])
                        ->whereNull('stores.archived_at')->exists()) {
                    throw ValidationException::withMessages([
                        'email' => 'Akun ini sudah menjadi anggota toko atau sudah menjadi Kasir aktif di toko lain.',
                    ]);
                }
            } else {
                if (! filled($validated['password'] ?? null)) {
                    throw ValidationException::withMessages([
                        'password' => "Password awal wajib untuk akun {$memberLabel} baru.",
                    ]);
                }
                $member = User::create([
                    'name' => trim($validated['name']),
                    'email' => $validated['email'],
                    'password' => $validated['password'],
                    'current_store_id' => $lockedStore->id,
                ]);
            }

            $member->stores()->attach($lockedStore->id, ['role' => $role]);
            app(PermissionRegistrar::class)->setPermissionsTeamId($lockedStore->id);
            $member->assignRole($role);
            if (! $created) {
                $fields = [];
                // Verified signup pending its first shop can accept an employee
                // invitation instead of accidentally provisioning an Owner.
                if ($member->onboarding_status === 'pending') {
                    $fields['onboarding_status'] = 'completed';
                }
                if ($member->current_store_id === null
                    || ! $member->stores()->whereKey($member->current_store_id)
                        ->whereNull('stores.archived_at')->exists()) {
                    $fields['current_store_id'] = $lockedStore->id;
                }
                if ($fields !== []) {
                    $member->forceFill($fields)->save();
                }
            }

            return $created;
        });

        return redirect()->route('store.members.index')
            ->with('success', $created
                ? "Akun {$memberLabel} baru dibuat. Sampaikan password awal secara aman. Untuk login Google, email akun baru harus diverifikasi dahulu."
                : "Akun terverifikasi ditambahkan sebagai {$memberLabel}. Password dan profil lama tidak diubah.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $store = $this->currentStore();
        $this->authorize('manageMembers', $store);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:24', 'regex:/^[0-9+().\s-]{6,24}$/u'],
            'avatar' => ['nullable', 'file', 'image', 'mimetypes:image/jpeg,image/png,image/webp', 'max:2048'],
            'password' => ['nullable', 'string', 'min:12', 'confirmed'],
            'current_password' => ['required_with:password', 'nullable', 'string'],
        ], [], [
            'name' => 'nama anggota',
            'phone' => 'nomor telepon',
            'avatar' => 'foto anggota',
            'password' => 'password baru anggota',
            'current_password' => 'password Owner saat ini',
        ]);

        $newAvatarPath = null;
        $oldAvatarPath = null;
        try {
            DB::transaction(function () use ($store, $user, $request, $data, &$newAvatarPath, &$oldAvatarPath): void {
                $lockedStore = Store::query()->whereKey($store->id)->whereNull('archived_at')->lockForUpdate()->firstOrFail();
                $this->authorize('manageMembers', $lockedStore);

                if (filled($data['password'] ?? null)) {
                    $owner = User::query()->whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                    if (! Hash::check((string) ($data['current_password'] ?? ''), (string) $owner->password)) {
                        throw ValidationException::withMessages([
                            'current_password' => 'Password Owner saat ini tidak sesuai.',
                        ]);
                    }
                }

                $member = $lockedStore->users()->whereKey($user->id)->firstOrFail();
                abort_unless(
                    in_array($member->pivot->role, ['cashier', 'employee'], true)
                        && (int) $member->id !== (int) $lockedStore->owner_id
                        && $member->isActive()
                        && ! $member->isSuperadmin()
                        && ! $this->hasAnotherActiveStore($member, $lockedStore),
                    403,
                    'Akun ini bukan Kasir eksklusif di toko aktif Anda.',
                );

                $oldAvatarPath = $member->avatar_path;
                if ($request->hasFile('avatar')) {
                    $photo = $request->file('avatar');
                    $newAvatarPath = Storage::disk('local')->putFileAs(
                        "member-avatars/users/{$member->id}",
                        $photo,
                        Str::uuid().'.'.$photo->extension(),
                    );
                    abort_unless(is_string($newAvatarPath), 500, 'Foto gagal disimpan. Coba lagi.');
                }

                $fields = ['name' => trim($data['name']), 'phone' => $data['phone'] ?? null];
                if ($newAvatarPath !== null) {
                    $fields['avatar_path'] = $newAvatarPath;
                }
                if (filled($data['password'] ?? null)) {
                    $fields['password'] = $data['password'];
                    $fields['must_change_password'] = true;
                }
                $member->forceFill($fields)->save();

                if (filled($data['password'] ?? null)) {
                    $member->tokens()->delete();
                    DB::table('sessions')->where('user_id', $member->id)->delete();
                }
            });
        } catch (\Throwable $exception) {
            if (is_string($newAvatarPath)) {
                Storage::disk('local')->delete($newAvatarPath);
            }
            throw $exception;
        }

        if ($newAvatarPath !== null && is_string($oldAvatarPath)
            && str_starts_with($oldAvatarPath, "member-avatars/users/{$user->id}/")) {
            Storage::disk('local')->delete($oldAvatarPath);
        }

        return redirect()->route('store.members.index')->with('success',
            filled($data['password'] ?? null)
                ? 'Profil dan password sementara kasir disimpan. Sampaikan password melalui jalur privat; kasir wajib mengubahnya saat login berikutnya.'
                : 'Profil kasir berhasil diperbarui.');
    }

    public function photo(User $user): BinaryFileResponse
    {
        $store = $this->currentStore();
        $this->authorize('manageMembers', $store);
        abort_unless($store->users()->whereKey($user->id)->exists(), 404);

        $path = $user->avatar_path;
        abort_unless(is_string($path) && str_starts_with($path, "member-avatars/users/{$user->id}/"), 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        $response = response()->file($disk->path($path), [
            'Content-Type' => $disk->mimeType($path),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    private function hasAnotherActiveStore(User $user, Store $store): bool
    {
        return $user->stores()
            ->where('stores.id', '!=', $store->id)
            ->whereNull('stores.archived_at')
            ->exists();
    }

    /** Toko aktif dijamin ada oleh middleware 'store'. */
    private function currentStore(): Store
    {
        return StoreContext::get() ?? abort(403, 'Tidak ada toko aktif.');
    }
}
