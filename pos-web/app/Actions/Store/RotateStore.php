<?php

namespace App\Actions\Store;

use App\Models\Store;
use App\Models\StoreLifecyclePurge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config as PermissionConfig;

/**
 * Retires a store ID so stale Android outboxes cannot repopulate reset data.
 * Tenant table and storage paths are intentionally fixed here; callers cannot
 * choose tables, disks, or filesystem paths.
 */
class RotateStore
{
    /** @var list<string> */
    private const TENANT_TABLES = [
        'attendance_records', 'sale_void_approval_requests', 'sale_voids', 'sale_refunds',
        'sale_payment_evidence', 'product_modifier_groups', 'modifier_options',
        'legacy_sync_previews', 'cashier_sale_stock_movements', 'cashier_stock_conflicts',
        'web_pos_idempotency', 'sync_accepted_envelopes', 'sale_items', 'sales',
        'cashflow_entries', 'cashflow_categories', 'cashier_sessions',
        'store_pos_settings', 'discount_vouchers', 'media', 'products',
        'categories', 'modifier_groups',
    ];

    /** @var list<string> */
    private const REPORT_TABLES = [
        'attendance_records', 'sale_void_approval_requests', 'sale_voids', 'sale_refunds',
        'sale_payment_evidence', 'cashier_sale_stock_movements', 'cashier_stock_conflicts',
        'web_pos_idempotency', 'sync_accepted_envelopes', 'sale_items', 'sales',
        'cashflow_entries', 'cashier_sessions', 'legacy_sync_previews',
    ];

    /** @var list<string> */
    private const PRESERVED_TABLES = [
        'categories', 'products', 'media', 'cashflow_categories', 'store_pos_settings',
        'discount_vouchers', 'modifier_groups', 'modifier_options', 'product_modifier_groups',
    ];

    /** @return array<string, int> */
    public function impact(Store $store): array
    {
        $counts = [];
        foreach (self::TENANT_TABLES as $table) {
            $counts[$table] = DB::table($table)->where('store_id', $store->id)->count();
        }

        return $counts;
    }

    /**
     * @param  'report_reset'|'hard_reset'|'delete'  $mode
     */
    public function handle(
        Store $store,
        User $actor,
        string $mode,
        string $reason,
        string $backupReference,
        string $currentPassword,
        ?string $expectedStoreName = null,
        ?string $expectedImpactHash = null,
    ): RotateStoreResult {
        abort_unless(in_array($mode, ['report_reset', 'hard_reset', 'delete'], true), 422, 'Jenis tindakan toko tidak valid.');

        $newStoreId = null;
        try {
            $result = DB::transaction(function () use ($store, $actor, $mode, $reason, $backupReference, $currentPassword, $expectedStoreName, $expectedImpactHash, &$newStoreId): RotateStoreResult {
                if (DB::connection()->getDriverName() === 'sqlite') {
                    // Match the Android/Web write guard: SQLite ignores FOR UPDATE,
                    // so acquire writer lock before checking counts or retiring ID.
                    DB::table('stores')->where('id', $store->id)
                        ->update(['archived_at' => DB::raw('archived_at')]);
                }
                $locked = Store::query()->whereKey($store->id)->lockForUpdate()->firstOrFail();
                $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
                abort_if($locked->archived_at !== null, 422, 'Outlet sudah diarsipkan.');
                abort_unless($lockedActor->isActive(), 403, 'Akun tidak aktif tidak dapat mengelola outlet.');
                if (! Hash::check($currentPassword, (string) $lockedActor->password)) {
                    throw ValidationException::withMessages(['password' => 'Password saat ini tidak sesuai.']);
                }
                if (! $lockedActor->isSuperadmin()) {
                    abort_unless((int) $locked->owner_id === (int) $lockedActor->id, 403, 'Hanya pemilik outlet yang dapat melakukan tindakan ini.');
                    if ($mode === 'delete') {
                        $ownedActiveStores = DB::table('stores')->where('owner_id', $lockedActor->id)
                            ->whereNull('archived_at')->count();
                        abort_if($ownedActiveStores <= 1, 422,
                            'Outlet terakhir tidak bisa dihapus dari akun ini. Pulihkan outlet atau hubungi Superadmin terlebih dahulu.');
                    }
                }
                if ($expectedStoreName !== null && ! hash_equals($locked->name, $expectedStoreName)) {
                    abort(422, 'Nama outlet berubah sejak halaman dibuka. Muat ulang halaman lalu konfirmasi ulang.');
                }

                $counts = $this->impact($locked);
                if ($expectedImpactHash !== null && ! hash_equals($this->impactHash($counts), $expectedImpactHash)) {
                    abort(422, 'Data outlet berubah sejak pratinjau. Muat ulang dampak tindakan sebelum melanjutkan.');
                }
                $members = $locked->users()->whereNull('users.deactivated_at')->orderBy('users.id')->get();
                $replacement = null;

                if ($mode !== 'delete') {
                    $replacement = Store::query()->create([
                        'owner_id' => $locked->owner_id,
                        'name' => $locked->name,
                        ...($mode === 'report_reset' ? [
                            'address' => $locked->address,
                            'phone' => $locked->phone,
                            'attendance_latitude' => $locked->attendance_latitude,
                            'attendance_longitude' => $locked->attendance_longitude,
                            'attendance_radius_m' => $locked->attendance_radius_m,
                        ] : []),
                    ]);
                    $newStoreId = (int) $replacement->id;

                    if ($mode === 'report_reset') {
                        $replacement->forceFill([
                            'owner_name' => $locked->owner_name,
                            'logo_path' => $locked->logo_path,
                            'logo_configured' => $locked->logo_configured,
                        ])->save();
                        $this->copyPublicMedia((int) $locked->id, (int) $replacement->id);
                        $this->movePreservedRows((int) $locked->id, (int) $replacement->id);
                        $this->rewriteStoredPaths($locked, $replacement);
                    }

                    foreach ($members as $member) {
                        $role = (string) $member->pivot->role;
                        abort_unless(in_array($role, ['owner', 'cashier', 'admin', 'employee'], true)
                            && Role::query()->where('name', $role)->whereNull('team_id')->exists(), 422,
                            'Role anggota tidak dikenal; perbaiki keanggotaan sebelum reset.');
                        $replacement->users()->syncWithoutDetaching([$member->id => ['role' => $role]]);
                        app(PermissionRegistrar::class)->setPermissionsTeamId($replacement->id);
                        if (! $member->hasRole($role)) {
                            $member->assignRole($role);
                        }
                    }
                }

                User::query()->where('current_store_id', $locked->id)->lockForUpdate()->get()
                    ->each(function (User $user) use ($locked, $replacement): void {
                        $replacementMember = $replacement !== null
                            && $user->isActive()
                            && $replacement->users()->whereKey($user->id)->exists();
                        $fallback = $replacementMember ? $replacement->id : $user->stores()
                            ->where('stores.id', '<>', $locked->id)
                            ->whereNull('stores.archived_at')->orderBy('stores.id')->first()?->id;
                        $user->forceFill(['current_store_id' => $fallback])->save();
                    });

                $purge = StoreLifecyclePurge::query()->create([
                    'id' => (string) Str::uuid(),
                    'store_id' => $locked->id,
                    'actor_user_id' => $lockedActor->id,
                    'replacement_store_id' => $replacement?->id,
                    'store_name' => $locked->name,
                    'action' => $mode,
                    'status' => 'pending',
                    'media_disk' => (string) config('sync.media_disk', 'public'),
                    'backup_reference' => trim($backupReference),
                    'reason' => trim($reason),
                ]);

                if ($mode === 'report_reset') {
                    foreach (self::REPORT_TABLES as $table) {
                        DB::table($table)->where('store_id', $locked->id)->delete();
                    }
                } elseif ($mode === 'hard_reset') {
                    foreach (self::TENANT_TABLES as $table) {
                        DB::table($table)->where('store_id', $locked->id)->delete();
                    }
                }

                $this->deleteTeamAssignments((int) $locked->id);
                $locked->forceFill([
                    'archived_at' => now(),
                    'replacement_store_id' => $replacement?->id,
                ])->save();

                if ($mode === 'delete') {
                    $locked->delete();
                }
                $locked->users()->detach();

                return new RotateStoreResult($replacement, $counts, $purge);
            });
        } catch (\Throwable $exception) {
            if ($newStoreId !== null && $mode === 'report_reset') {
                Storage::disk((string) config('sync.media_disk', 'public'))
                    ->deleteDirectory("media/stores/{$newStoreId}");
            }
            throw $exception;
        }

        $this->cleanupOldFiles($result->purge);

        return new RotateStoreResult(
            $result->replacementStore,
            $result->counts,
            $result->purge->fresh(),
        );
    }

    /** @param array<string, int> $counts */
    public function impactHash(array $counts): string
    {
        ksort($counts);

        return hash('sha256', json_encode($counts, JSON_THROW_ON_ERROR));
    }

    private function copyPublicMedia(int $oldStoreId, int $newStoreId): void
    {
        $disk = (string) config('sync.media_disk', 'public');
        $filesystem = Storage::disk($disk);
        $old = "media/stores/{$oldStoreId}";
        $new = "media/stores/{$newStoreId}";

        foreach ($filesystem->allFiles($old) as $path) {
            $target = $new.substr($path, strlen($old));
            abort_unless($filesystem->copy($path, $target), 503, 'Gagal menyalin media outlet; reset dibatalkan.');
        }
    }

    private function movePreservedRows(int $oldStoreId, int $newStoreId): void
    {
        foreach (self::PRESERVED_TABLES as $table) {
            DB::table($table)->where('store_id', $oldStoreId)->update(['store_id' => $newStoreId]);
        }
    }

    private function rewriteStoredPaths(Store $old, Store $replacement): void
    {
        $oldPrefix = "media/stores/{$old->id}/";
        $newPrefix = "media/stores/{$replacement->id}/";
        $rewrite = static fn (?string $path): ?string => $path !== null && str_starts_with($path, $oldPrefix)
            ? $newPrefix.substr($path, strlen($oldPrefix))
            : $path;

        $replacement->forceFill(['logo_path' => $rewrite($old->logo_path)])->save();

        $settings = DB::table('store_pos_settings')->where('store_id', $replacement->id)->first();
        if ($settings !== null) {
            DB::table('store_pos_settings')->where('store_id', $replacement->id)->update([
                'qris_image_path' => $rewrite($settings->qris_image_path),
                'receipt_logo_path' => $rewrite($settings->receipt_logo_path),
            ]);
        }

        DB::table('media')->where('store_id', $replacement->id)->whereNotNull('remote_url')
            ->select(['id', 'remote_url'])->get()->each(function (object $media) use ($oldPrefix, $newPrefix, $replacement): void {
                $remoteUrl = str_replace($oldPrefix, $newPrefix, (string) $media->remote_url);
                if ($remoteUrl !== $media->remote_url) {
                    DB::table('media')->where('store_id', $replacement->id)->where('id', $media->id)->update(['remote_url' => $remoteUrl]);
                }
            });
    }

    private function deleteTeamAssignments(int $storeId): void
    {
        $teamKey = PermissionConfig::teamForeignKey();
        DB::table(PermissionConfig::modelHasRolesTable())->where($teamKey, $storeId)->delete();
        DB::table(PermissionConfig::modelHasPermissionsTable())->where($teamKey, $storeId)->delete();
        DB::table((string) config('permission.table_names.roles'))->where($teamKey, $storeId)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function cleanupOldFiles(StoreLifecyclePurge $purge): void
    {
        abort_unless(preg_match('/^[1-9][0-9]*$/', (string) $purge->store_id), 500, 'Manifest pembersihan tidak valid.');
        abort_unless(array_key_exists($purge->media_disk, (array) config('filesystems.disks')), 500, 'Disk media pada manifest tidak diizinkan.');

        try {
            $oldId = (int) $purge->store_id;
            $publicPath = "media/stores/{$oldId}";
            $privatePath = "payment-evidence/stores/{$oldId}";
            $attendancePath = "attendance/stores/{$oldId}";
            $importPath = "imports/stores/{$oldId}";

            // For report reset, catalogue/config media already has a copied destination.
            $publicRemoved = Storage::disk($purge->media_disk)->allFiles($publicPath) === []
                || Storage::disk($purge->media_disk)->deleteDirectory($publicPath);
            $privateRemoved = Storage::disk('local')->allFiles($privatePath) === []
                || Storage::disk('local')->deleteDirectory($privatePath);
            $attendanceRemoved = Storage::disk('local')->allFiles($attendancePath) === []
                || Storage::disk('local')->deleteDirectory($attendancePath);
            $importsRemoved = Storage::disk('local')->allFiles($importPath) === []
                || Storage::disk('local')->deleteDirectory($importPath);
            $publicRemaining = Storage::disk($purge->media_disk)->allFiles($publicPath);
            $privateRemaining = Storage::disk('local')->allFiles($privatePath);
            $attendanceRemaining = Storage::disk('local')->allFiles($attendancePath);
            $importsRemaining = Storage::disk('local')->allFiles($importPath);
            abort_if(! $publicRemoved || ! $privateRemoved || ! $attendanceRemoved || ! $importsRemoved
                || $publicRemaining !== [] || $privateRemaining !== [] || $attendanceRemaining !== [] || $importsRemaining !== [], 503,
                'File outlet lama masih tersisa; pembersihan tertunda.');

            $purge->forceFill(['status' => 'complete', 'cleanup_error' => null, 'completed_at' => now()])->save();
        } catch (\Throwable $exception) {
            report($exception);
            $purge->forceFill(['status' => 'pending', 'cleanup_error' => 'Storage cleanup gagal; perlu retry terautorisasi.'])->save();
        }
    }
}
