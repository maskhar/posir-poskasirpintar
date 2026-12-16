<?php

namespace App\Http\Controllers\Web\Admin;

use App\Actions\Store\CreateStore;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\StoreLifecyclePurge;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Support\Config as PermissionConfig;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Models\Role;

class AdminStoreLifecycleController extends Controller
{
    /** The fixed table list is intentional; never accept table/path names from the request. */
    private const TENANT_TABLES = [
        // Children first: the hard-reset path retains the archived store row,
        // so ON DELETE CASCADE cannot clean these tenant-scoped rows for us.
        'attendance_records', 'sale_void_approval_requests', 'sale_voids', 'sale_refunds',
        'sale_payment_evidence', 'product_modifier_groups', 'modifier_options',
        'legacy_sync_previews', 'cashier_sale_stock_movements', 'cashier_stock_conflicts',
        'web_pos_idempotency', 'sync_accepted_envelopes', 'sale_items', 'sales', 'cashflow_entries',
        'cashflow_categories', 'cashier_sessions', 'store_pos_settings', 'discount_vouchers', 'media',
        'products', 'categories', 'modifier_groups',
    ];

    public function impact(Store $store): JsonResponse
    {
        $publicDisk = (string) config('sync.media_disk', 'public');
        $publicPath = "media/stores/{$store->id}";
        $privatePath = "payment-evidence/stores/{$store->id}";
        $attendancePath = "attendance/stores/{$store->id}";
        $importPath = "imports/stores/{$store->id}";
        $publicFiles = $this->files($publicDisk, $publicPath);
        $privateFiles = $this->files('local', $privatePath);
        $attendanceFiles = $this->files('local', $attendancePath);
        $importFiles = $this->files('local', $importPath);
        $counts = [];
        foreach (self::TENANT_TABLES as $table) {
            $counts[$table] = DB::table($table)->where('store_id', $store->id)->count();
        }

        return response()->json([
            'store_id' => (int) $store->id,
            'store_name' => $store->name,
            'archived' => $store->archived_at !== null,
            'replacement_store_id' => $store->replacement_store_id,
            'counts' => $counts,
            'members' => $store->users()->count(),
            'public_images' => ['files' => count($publicFiles), 'bytes' => $this->bytes($publicDisk, $publicFiles)],
            'private_payment_evidence' => ['files' => count($privateFiles), 'bytes' => $this->bytes('local', $privateFiles)],
            'private_attendance_photos' => ['files' => count($attendanceFiles), 'bytes' => $this->bytes('local', $attendanceFiles)],
            'import_previews' => ['files' => count($importFiles), 'bytes' => $this->bytes('local', $importFiles)],
            'warning' => 'Operasi membuat ID toko lama tidak dapat digunakan untuk sinkronisasi. Outbox di perangkat lama harus diselesaikan atau diekspor sebelum tindakan.',
            'backup_warning' => 'Salinan backup tidak ikut terhapus. backup_reference adalah konfirmasi operator, bukan verifikasi otomatis.',
        ]);
    }

    public function hardReset(Request $request, Store $store, CreateStore $createStore): RedirectResponse
    {
        $this->assertEnabled();
        $this->validateDangerRequest($request, $store, 'RESET');
        $actor = $request->user();
        $newStore = null;
        $purge = null;

        DB::transaction(function () use ($request, $store, $actor, $createStore, &$newStore, &$purge): void {
            DB::table('stores')->where('id', $store->id)->update(['archived_at' => DB::raw('archived_at')]);
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $this->assertConfirmation($request, $locked, 'RESET');
            abort_if($locked->archived_at !== null, 422, 'Toko sudah diarsipkan. Gunakan halaman toko pengganti atau alur arsip biasa.');
            $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertPassword($lockedActor, (string) $request->input('password'));

            $owner = User::query()->whereKey($locked->owner_id)->lockForUpdate()->firstOrFail();
            abort_unless($owner->isActive(), 422, 'Owner toko harus aktif.');

            $members = $locked->users()
                ->whereNull('users.deactivated_at')
                ->orderBy('users.id')
                ->get();

            $newStore = $createStore->handle($owner, $locked->name);
            foreach ($members as $member) {
                if ((int) $member->id === (int) $owner->id) {
                    continue;
                }
                $role = (string) $member->pivot->role;
                // Unknown or platform-level roles must fail atomically, never grant platform access.
                abort_unless(in_array($role, ['owner', 'cashier', 'admin', 'employee'], true)
                    && Role::query()->where('name', $role)->whereNull('team_id')->exists(), 422,
                    'Role anggota toko tidak dikenali; perbaiki keanggotaan sebelum hard reset.');
                $newStore->users()->syncWithoutDetaching([$member->id => ['role' => $role]]);
                app(PermissionRegistrar::class)->setPermissionsTeamId($newStore->id);
                if (! $member->hasRole($role)) {
                    $member->assignRole($role);
                }
            }
            // Repair every pointer, including deactivated and legacy users without membership.
            User::query()->where('current_store_id', $locked->id)->lockForUpdate()->get()
                ->each(function (User $user) use ($newStore, $locked): void {
                    $replacementMember = $user->isActive()
                        && $newStore->users()->whereKey($user->id)->exists();
                    $fallback = $replacementMember ? $newStore->id : $user->stores()
                        ->where('stores.id', '<>', $locked->id)
                        ->whereNull('stores.archived_at')
                        ->orderBy('stores.id')->first()?->id;
                    $user->forceFill(['current_store_id' => $fallback])->save();
                });

            $purge = $this->newPurge($locked, $lockedActor, 'hard_reset', (int) $newStore->id, $request);

            // Freeze old ID before clearing tenant data; middleware then rejects old APK sync.
            $locked->forceFill(['archived_at' => now(), 'replacement_store_id' => $newStore->id])->save();
            $this->deleteTeamAssignments((int) $locked->id);
            $this->deleteTenantRows((int) $locked->id);
            $locked->users()->detach();
        });

        $this->cleanupFiles($purge);

        return redirect()->route('admin.stores.show', $newStore)
            ->with('success', $this->completionMessage($purge, 'Hard reset selesai. Toko kosong memakai ID baru; anggota aktif dan perannya tetap ada.'));
    }

    public function deletePermanent(Request $request, Store $store): RedirectResponse
    {
        $this->assertEnabled();
        $this->validateDangerRequest($request, $store, 'HAPUS');
        $actor = $request->user();
        $purge = null;

        DB::transaction(function () use ($store, $actor, $request, &$purge): void {
            DB::table('stores')->where('id', $store->id)->update(['archived_at' => DB::raw('archived_at')]);
            $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
            $this->assertConfirmation($request, $locked, 'HAPUS');
            $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $this->assertPassword($lockedActor, (string) $request->input('password'));
            $purge = $this->newPurge($locked, $lockedActor, 'delete', null, $request);

            // Never remove user accounts. Preserve access to each other active store.
            User::query()->where('current_store_id', $locked->id)->lockForUpdate()->get()->each(function (User $user) use ($locked): void {
                $fallback = $user->stores()
                    ->where('stores.id', '<>', $locked->id)
                    ->whereNull('stores.archived_at')
                    ->orderBy('stores.id')
                    ->first();
                $user->forceFill(['current_store_id' => $fallback?->id])->save();
            });

            $this->deleteTeamAssignments((int) $locked->id);
            // FK cascades clear tenant entities and membership, but not global/user data.
            $locked->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        });

        $this->cleanupFiles($purge);

        return redirect()->route('admin.stores.index')->with([
            'success' => $this->completionMessage($purge, 'Toko dan data tenant berhasil dihapus permanen.'),
            'store_lifecycle_purge_id' => $purge->id,
        ]);
    }

    public function retryCleanup(Request $request, StoreLifecyclePurge $purgeJob): RedirectResponse
    {
        $this->assertEnabled();
        $request->validate(['password' => ['required', 'string']]);
        $this->assertPassword($request->user(), (string) $request->input('password'));

        if ($purgeJob->status === 'pending') {
            $this->cleanupFiles($purgeJob);
        }

        return back()->with($purgeJob->fresh()->status === 'complete' ? 'success' : 'error',
            $purgeJob->fresh()->status === 'complete'
                ? 'Pembersihan file selesai.'
                : 'Pembersihan file masih tertunda. Periksa akses storage lalu coba lagi.');
    }

    private function validateDangerRequest(Request $request, Store $store, string $verb): void
    {
        $data = $request->validate([
            'confirmation_name' => ['required', 'string', 'max:255'],
            'confirmation_phrase' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'backup_reference' => ['required', 'string', 'min:8', 'max:255'],
            'acknowledge_irreversible' => ['required', 'accepted'],
        ]);

        $this->assertConfirmation($request, $store, $verb);
        $this->assertPassword($request->user(), $data['password']);
    }

    private function assertConfirmation(Request $request, Store $store, string $verb): void
    {
        if (! hash_equals((string) $store->name, trim((string) $request->input('confirmation_name')))) {
            throw ValidationException::withMessages(['confirmation_name' => 'Nama toko harus sama persis dengan nama toko yang tampil.']);
        }

        if (! hash_equals("{$verb} {$store->id}", trim((string) $request->input('confirmation_phrase')))) {
            throw ValidationException::withMessages(['confirmation_phrase' => "Ketik persis {$verb} {$store->id} untuk melanjutkan."]);
        }
    }

    private function assertPassword(User $actor, string $password): void
    {
        if (! Hash::check($password, (string) $actor->password)) {
            throw ValidationException::withMessages(['password' => 'Password Superadmin saat ini tidak cocok.']);
        }
    }

    private function assertEnabled(): void
    {
        abort_unless((bool) config('store_lifecycle.destructive_enabled'), 503, 'Aksi destruktif dinonaktifkan. Verifikasi backup dan aktifkan melalui konfigurasi deployment terlebih dahulu.');
    }

    private function newPurge(Store $store, User $actor, string $action, ?int $replacementId, Request $request): StoreLifecyclePurge
    {
        return StoreLifecyclePurge::query()->create([
            'id' => (string) Str::uuid(),
            'store_id' => $store->id,
            'actor_user_id' => $actor->id,
            'replacement_store_id' => $replacementId,
            'store_name' => $store->name,
            'action' => $action,
            'status' => 'pending',
            'media_disk' => (string) config('sync.media_disk', 'public'),
            'backup_reference' => trim((string) $request->input('backup_reference')),
            'reason' => trim((string) $request->input('reason')),
        ]);
    }

    private function deleteTeamAssignments(int $storeId): void
    {
        $teamKey = PermissionConfig::teamForeignKey();
        DB::table(PermissionConfig::modelHasRolesTable())->where($teamKey, $storeId)->delete();
        DB::table(PermissionConfig::modelHasPermissionsTable())->where($teamKey, $storeId)->delete();
        DB::table((string) config('permission.table_names.roles'))->where($teamKey, $storeId)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function deleteTenantRows(int $storeId): void
    {
        foreach (self::TENANT_TABLES as $table) {
            DB::table($table)->where('store_id', $storeId)->delete();
        }
    }

    /** @return list<string> */
    private function files(string $disk, string $directory): array
    {
        try {
            return Storage::disk($disk)->allFiles($directory);
        } catch (\Throwable $exception) {
            report($exception);
            abort(503, 'Metadata storage tidak dapat dibaca; tindakan dibatalkan.');
        }
    }

    /** @param list<string> $files */
    private function bytes(string $disk, array $files): int
    {
        $bytes = 0;
        try {
            foreach ($files as $file) {
                $bytes += Storage::disk($disk)->size($file);
            }
        } catch (\Throwable $exception) {
            report($exception);
            abort(503, 'Ukuran media tidak dapat diverifikasi; tindakan dibatalkan.');
        }

        return $bytes;
    }

    private function cleanupFiles(StoreLifecyclePurge $purge): void
    {
        // Store ID, disk and paths come only from the immutable server-side manifest.
        abort_unless(preg_match('/^[1-9][0-9]*$/', (string) $purge->store_id), 500, 'Manifest pembersihan tidak valid.');
        abort_unless(array_key_exists($purge->media_disk, (array) config('filesystems.disks')), 500, 'Disk media pada manifest tidak diizinkan.');

        try {
            $publicPath = "media/stores/{$purge->store_id}";
            $privatePath = "payment-evidence/stores/{$purge->store_id}";
            $attendancePath = "attendance/stores/{$purge->store_id}";
            $importPath = "imports/stores/{$purge->store_id}";
            $publicRemoved = Storage::disk($purge->media_disk)->allFiles($publicPath) === []
                || Storage::disk($purge->media_disk)->deleteDirectory($publicPath);
            $privateRemoved = Storage::disk('local')->allFiles($privatePath) === []
                || Storage::disk('local')->deleteDirectory($privatePath);
            $attendanceRemoved = Storage::disk('local')->allFiles($attendancePath) === []
                || Storage::disk('local')->deleteDirectory($attendancePath);
            $importsRemoved = Storage::disk('local')->allFiles($importPath) === []
                || Storage::disk('local')->deleteDirectory($importPath);
            $publicRemaining = Storage::disk($purge->media_disk)->allFiles("media/stores/{$purge->store_id}");
            $privateRemaining = Storage::disk('local')->allFiles("payment-evidence/stores/{$purge->store_id}");
            $attendanceRemaining = Storage::disk('local')->allFiles($attendancePath);
            $importsRemaining = Storage::disk('local')->allFiles($importPath);
            if (! $publicRemoved || ! $privateRemoved || ! $attendanceRemoved || ! $importsRemoved
                || $publicRemaining !== [] || $privateRemaining !== [] || $attendanceRemaining !== [] || $importsRemaining !== []) {
                throw new \RuntimeException('Scoped storage directory masih berisi file atau tidak dapat dihapus.');
            }

            $purge->forceFill(['status' => 'complete', 'cleanup_error' => null, 'completed_at' => now()])->save();
        } catch (\Throwable $exception) {
            report($exception);
            $purge->forceFill(['status' => 'pending', 'cleanup_error' => 'Storage cleanup gagal; perlu retry terautorisasi.'])->save();
        }
    }

    private function completionMessage(StoreLifecyclePurge $purge, string $success): string
    {
        return $purge->fresh()->status === 'complete'
            ? $success.' Backup yang dibuat sebelumnya tetap dipertahankan sesuai retensinya.'
            : $success.' Data database sudah dihapus; pembersihan file tertunda. Purge ID: '.$purge->id;
    }
}
