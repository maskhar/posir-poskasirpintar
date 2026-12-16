<?php

namespace App\Actions\Admin;

use App\Models\Store;
use App\Models\User;
use App\Models\UserLifecyclePurge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config as PermissionConfig;

class DeleteUserPermanently
{
    private const TENANT_TABLES = [
        'categories', 'products', 'media', 'cashier_sessions', 'sales', 'sale_items',
        'cashflow_categories', 'cashflow_entries', 'cashier_sale_stock_movements',
        'cashier_stock_conflicts', 'sync_accepted_envelopes', 'sale_payment_evidence',
        'sale_refunds', 'modifier_groups', 'modifier_options', 'product_modifier_groups',
        'sale_voids', 'sale_void_approval_requests', 'store_pos_settings', 'discount_vouchers',
        'attendance_records',
    ];

    /** @return array<string,mixed> */
    public function impact(User $target, User $actor): array
    {
        $plan = $this->plan($target);
        $snapshot = $this->snapshot($plan, (int) $target->id);

        return [
            'user_id' => (int) $target->id,
            'owned_stores' => $plan['owned_stores'],
            'owned_stores_count' => count($plan['owned_stores']),
            'member_stores' => $plan['member_stores'],
            'member_stores_count' => count($plan['member_stores']),
            'exclusive_members' => $plan['exclusive_members'],
            'shared_members' => $plan['shared_members'],
            'business_rows' => array_sum($snapshot['table_counts']),
            'table_counts' => $snapshot['table_counts'],
            'storage_files' => count($snapshot['file_inventory']),
            'storage_bytes' => array_sum(array_column($snapshot['file_inventory'], 'size')),
            'target_avatar_files' => $snapshot['target_avatar_files'],
            'attendance_records' => $snapshot['attendance_records_by_user'],
            'attendance_selfie_files' => $snapshot['attendance_selfie_files'],
            'attendance_selfie_bytes' => $snapshot['attendance_selfie_bytes'],
            'blocked_reason' => $this->blockedReason($target, $actor),
            'impact_fingerprint' => $this->fingerprint($target, $plan, $snapshot),
        ];
    }

    /** @param array{confirmation_email:string,confirmation_phrase:string,password:string,reason:string,backup_reference:string,impact_fingerprint:string} $data */
    public function handle(User $target, User $actor, array $data): UserLifecyclePurge
    {
        // Refuse a DB delete when scoped storage cannot even be enumerated.
        $this->impact($target, $actor);

        $purge = DB::transaction(function () use ($target, $actor, $data): UserLifecyclePurge {
            // SQLite ignores FOR UPDATE: a no-op write serializes concurrent
            // user deletion, role/membership changes and password rechecks.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::table('users')->where('id', $target->id)
                    ->update(['onboarding_status' => DB::raw('onboarding_status')]);
            }

            $lockedActor = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $lockedTarget = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            abort_unless($lockedActor->isActive() && $lockedActor->isSuperadmin(), 403);
            $blocked = $this->blockedReason($lockedTarget, $lockedActor);
            abort_if($blocked !== null, 422, $blocked);
            if (! Hash::check($data['password'], (string) $lockedActor->password)) {
                throw ValidationException::withMessages(['password' => 'Password Superadmin saat ini tidak cocok.']);
            }
            if (! hash_equals((string) $lockedTarget->email, trim($data['confirmation_email']))) {
                throw ValidationException::withMessages(['confirmation_email' => 'Email harus sama persis dengan akun yang akan dihapus.']);
            }
            if (! hash_equals("HAPUS {$lockedTarget->id}", trim($data['confirmation_phrase']))) {
                throw ValidationException::withMessages(['confirmation_phrase' => "Ketik persis HAPUS {$lockedTarget->id} untuk melanjutkan."]);
            }

            $plan = $this->plan($lockedTarget);
            // Re-read every displayed DB/media count after locking, before the
            // first destructive write. Scope changes and new files invalidate consent.
            $snapshot = $this->snapshot($plan, (int) $lockedTarget->id);
            if (! hash_equals($this->fingerprint($lockedTarget, $plan, $snapshot), $data['impact_fingerprint'])) {
                throw ValidationException::withMessages([
                    'impact_fingerprint' => 'Dampak penghapusan berubah. Muat ulang rincian dan konfirmasi ulang sebelum menghapus.',
                ]);
            }
            $storeIds = $plan['store_ids'];
            $deletedUserIds = $plan['deleted_user_ids'];
            $purge = UserLifecyclePurge::query()->create([
                'id' => (string) Str::uuid(),
                'actor_user_id' => $lockedActor->id,
                'subject_fingerprint' => hash_hmac('sha256', (string) $lockedTarget->id, (string) config('app.key')),
                'store_ids' => $storeIds,
                'avatar_user_ids' => $deletedUserIds,
                'attendance_photo_directories' => $plan['attendance_photo_directories'],
                'stores_deleted' => count($storeIds),
                'users_deleted' => count($deletedUserIds),
                'media_disk' => (string) config('sync.media_disk', 'public'),
                'backup_reference' => trim($data['backup_reference']),
                'reason' => trim($data['reason']),
                'status' => 'pending',
            ]);

            // Before FK cascades, repair every surviving account's active
            // outlet pointer, including legacy users without membership.
            if ($storeIds !== []) {
                User::query()->whereIn('current_store_id', $storeIds)
                    ->whereNotIn('id', $deletedUserIds)->lockForUpdate()->get()
                    ->each(function (User $user) use ($storeIds): void {
                        $fallback = $user->stores()->whereNotIn('stores.id', $storeIds)
                            ->whereNull('stores.archived_at')->orderBy('stores.id')->first()?->id;
                        $user->forceFill(['current_store_id' => $fallback])->save();
                    });

                $teamKey = PermissionConfig::teamForeignKey();
                DB::table(PermissionConfig::modelHasRolesTable())->whereIn($teamKey, $storeIds)->delete();
                DB::table(PermissionConfig::modelHasPermissionsTable())->whereIn($teamKey, $storeIds)->delete();
                DB::table((string) config('permission.table_names.roles'))->whereIn($teamKey, $storeIds)->delete();
            }

            // Keep other merchants' financial/sync rows, but strip identity
            // belonging to users being erased. An old token cannot be reused.
            foreach (['sales', 'sale_items', 'cashier_sessions', 'cashflow_entries'] as $table) {
                DB::table($table)->whereIn('created_by_user_id', $deletedUserIds)
                    ->update(['created_by_user_id' => null]);
            }
            DB::table('cashier_stock_conflicts')->whereIn('resolved_by_user_id', $deletedUserIds)
                ->update(['resolved_by_user_id' => null]);
            DB::table('sync_accepted_envelopes')->whereIn('actor_user_id', $deletedUserIds)
                ->update(['actor_user_id' => null]);
            foreach (['uploaded_by_user_id', 'verified_by_user_id'] as $field) {
                DB::table('sale_payment_evidence')->whereIn($field, $deletedUserIds)->update([$field => null]);
            }

            // Donations are platform financial records, not tenant POS sales.
            // Retain amount/order but erase personal details from linked rows.
            DB::table('donations')->whereIn('user_id', $deletedUserIds)->update([
                'user_id' => null, 'donor_name' => 'Pengguna dihapus',
                'donor_email' => null, 'message' => null,
            ]);

            // Subscription grants are owner entitlements, not transferable
            // user records. Purge them with the owner; remove owner-linked
            // audit details and anonymize actor links in any surviving logs.
            DB::table('owner_subscription_grants')->whereIn('owner_user_id', $deletedUserIds)->delete();
            DB::table('owner_subscription_audits')->whereIn('owner_user_id', $deletedUserIds)->delete();
            DB::table('owner_subscription_audits')->whereIn('actor_user_id', $deletedUserIds)
                ->update(['actor_user_id' => null]);

            DB::table('attendance_records')->whereIn('user_id', $deletedUserIds)->delete();

            $users = User::query()->whereIn('id', $deletedUserIds)->lockForUpdate()->get();
            $emails = $users->pluck('email')->all();
            $morph = $lockedTarget->getMorphClass();
            DB::table('personal_access_tokens')->where('tokenable_type', $morph)
                ->whereIn('tokenable_id', $deletedUserIds)->delete();
            DB::table('sessions')->whereIn('user_id', $deletedUserIds)->delete();
            DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
            if (Schema::hasTable('notifications')) {
                DB::table('notifications')->where('notifiable_type', $morph)
                    ->whereIn('notifiable_id', $deletedUserIds)->delete();
            }
            DB::table(PermissionConfig::modelHasRolesTable())->where('model_type', $morph)
                ->whereIn(PermissionConfig::morphKey(), $deletedUserIds)->delete();
            DB::table(PermissionConfig::modelHasPermissionsTable())->where('model_type', $morph)
                ->whereIn(PermissionConfig::morphKey(), $deletedUserIds)->delete();

            if ($storeIds !== []) {
                Store::query()->whereIn('id', $storeIds)->delete();
            }
            User::query()->whereIn('id', $deletedUserIds)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $purge;
        });

        $this->cleanup($purge);

        return $purge->fresh();
    }

    public function cleanup(UserLifecyclePurge $purge): void
    {
        if ($purge->status === 'complete') {
            return;
        }

        try {
            $storeIds = $this->validIds($purge->store_ids);
            $userIds = $this->validIds($purge->avatar_user_ids);
            $attendanceDirectories = $this->validAttendanceDirectories($purge->attendance_photo_directories ?? []);
            $mediaDisk = (string) $purge->media_disk;
            abort_unless(array_key_exists($mediaDisk, (array) config('filesystems.disks')), 500, 'Disk media tidak valid.');

            foreach ([...$this->cleanupDirectories($storeIds, $userIds, $mediaDisk), ...array_map(
                static fn (string $directory): array => ['local', $directory], $attendanceDirectories,
            )] as [$diskName, $directory]) {
                $disk = Storage::disk($diskName);
                $disk->deleteDirectory($directory);
                if ($disk->directoryExists($directory) || $disk->allFiles($directory) !== []) {
                    throw new \RuntimeException('Folder storage masih berisi file: '.$directory);
                }
            }
            // Drop direct IDs once cleanup is verified. Retain only counts,
            // irreversible fingerprint and actor/reason for platform audit.
            $purge->forceFill([
                'store_ids' => [], 'avatar_user_ids' => [], 'attendance_photo_directories' => [], 'status' => 'complete',
                'cleanup_error' => null, 'completed_at' => now(),
            ])->save();
        } catch (\Throwable $exception) {
            report($exception);
            $purge->forceFill([
                'status' => 'pending',
                'cleanup_error' => 'Pembersihan storage gagal. Ulangi dengan otorisasi Superadmin.',
            ])->save();
        }
    }

    /** @return array<string,mixed> */
    private function plan(User $target): array
    {
        $owned = Store::query()->where('owner_id', $target->id)->orderBy('id')->get(['id', 'name']);
        $storeIds = $owned->pluck('id')->map(fn ($id) => (int) $id)->all();
        $members = $storeIds === [] ? collect() : User::query()->whereIn('id',
            DB::table('store_user')->whereIn('store_id', $storeIds)
                ->where('user_id', '!=', $target->id)->distinct()->pluck('user_id')
        )->orderBy('id')->get();

        $exclusive = collect();
        $shared = collect();
        foreach ($members as $member) {
            $hasOtherStore = $member->stores()->whereNotIn('stores.id', $storeIds)->exists()
                || Store::query()->where('owner_id', $member->id)->whereNotIn('id', $storeIds)->exists();
            ($hasOtherStore || $member->isSuperadmin() ? $shared : $exclusive)->push($member);
        }

        $memberStores = $target->stores()->whereNotIn('stores.id', $storeIds)
            ->orderBy('stores.id')->get(['stores.id', 'stores.name']);
        $summary = fn (User $member): array => $member->only(['id', 'name', 'email']);

        return [
            'owned_stores' => $owned->map(fn (Store $store): array => $store->only(['id', 'name']))->all(),
            'member_stores' => $memberStores->map(fn (Store $store): array => $store->only(['id', 'name']))->all(),
            'exclusive_members' => $exclusive->map($summary)->all(),
            'shared_members' => $shared->map($summary)->all(),
            'store_ids' => $storeIds,
            'deleted_user_ids' => array_values(array_unique(array_map('intval',
                array_merge([(int) $target->id], $exclusive->pluck('id')->all())))),
            'attendance_photo_directories' => DB::table('attendance_records')
                ->whereIn('user_id', array_values(array_unique(array_map('intval',
                    array_merge([(int) $target->id], $exclusive->pluck('id')->all())))))
                ->orderBy('store_id')->orderBy('id')
                ->get(['store_id', 'id'])
                ->map(fn ($row): string => "attendance/stores/{$row->store_id}/{$row->id}")
                ->all(),
        ];
    }

    private function blockedReason(User $target, User $actor): ?string
    {
        if ($target->is($actor)) {
            return 'Akun Superadmin sendiri tidak boleh dihapus.';
        }

        return $target->isSuperadmin() ? 'Akun Superadmin tidak boleh dihapus permanen.' : null;
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $snapshot */
    private function fingerprint(User $target, array $plan, array $snapshot): string
    {
        $ids = fn (array $items): array => array_map('intval', array_column($items, 'id'));
        $scope = [
            'target_id' => (int) $target->id,
            'owned_store_ids' => $ids($plan['owned_stores']),
            'member_store_ids' => $ids($plan['member_stores']),
            'exclusive_member_ids' => $ids($plan['exclusive_members']),
            'shared_member_ids' => $ids($plan['shared_members']),
            'deleted_user_ids' => $plan['deleted_user_ids'],
            'table_counts' => $snapshot['table_counts'],
            'subscription_state' => $snapshot['subscription_state'],
            'file_inventory' => $snapshot['file_inventory'],
        ];
        // Only ID sets are unordered. Preserve table names and canonical
        // file paths/sizes: same totals may still mean different data.
        foreach (['owned_store_ids', 'member_store_ids', 'exclusive_member_ids',
            'shared_member_ids', 'deleted_user_ids'] as $key) {
            sort($scope[$key], SORT_NUMERIC);
        }

        return hash_hmac('sha256', json_encode($scope, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    private function snapshot(array $plan, int $targetId): array
    {
        $storeIds = $plan['store_ids'];
        $userIds = $plan['deleted_user_ids'];
        $counts = [];
        foreach (self::TENANT_TABLES as $table) {
            $counts[$table] = $storeIds === [] ? 0 : DB::table($table)->whereIn('store_id', $storeIds)->count();
        }

        // These records are also removed by user/store foreign-key cascades,
        // although they are not store-scoped business entities themselves.
        $counts['store_user'] = ($storeIds === [] && $userIds === []) ? 0 : DB::table('store_user')
            ->where(fn ($query) => $query
                ->when($storeIds !== [], fn ($query) => $query->whereIn('store_id', $storeIds))
                ->when($userIds !== [], fn ($query) => $query->orWhereIn('user_id', $userIds)))
            ->count();
        $counts['business_profiles'] = $userIds === [] ? 0
            : DB::table('business_profiles')->whereIn('owner_id', $userIds)->count();
        $counts['owner_subscription_grants'] = $userIds === [] ? 0
            : DB::table('owner_subscription_grants')->whereIn('owner_user_id', $userIds)->count();
        $counts['owner_subscription_audits'] = $userIds === [] ? 0
            : DB::table('owner_subscription_audits')->where(fn ($query) => $query
                ->whereIn('owner_user_id', $userIds)->orWhereIn('actor_user_id', $userIds))->count();
        $counts['legacy_sync_previews'] = ($storeIds === [] && $userIds === []) ? 0 : DB::table('legacy_sync_previews')
            ->where(fn ($query) => $query
                ->when($storeIds !== [], fn ($query) => $query->whereIn('store_id', $storeIds))
                ->when($userIds !== [], fn ($query) => $query->orWhereIn('user_id', $userIds)))
            ->count();

        $attendanceRecordsByUser = $userIds === [] ? 0 : DB::table('attendance_records')->whereIn('user_id', $userIds)->count();

        $inventory = [];
        $avatars = 0;
        $directories = [...$this->cleanupDirectories($storeIds, $plan['deleted_user_ids'],
            (string) config('sync.media_disk', 'public')), ...array_map(
                static fn (string $directory): array => ['local', $directory], $plan['attendance_photo_directories'],
            )];
        foreach ($directories as [$diskName, $directory]) {
            try {
                $disk = Storage::disk($diskName);
                foreach ($disk->allFiles($directory) as $path) {
                    $inventory[] = ['disk' => $diskName, 'path' => $path, 'size' => $disk->size($path)];
                    if ($directory === "member-avatars/users/{$targetId}") {
                        $avatars++;
                    }
                }
            } catch (\Throwable $exception) {
                report($exception);
                abort(503, 'Storage tidak dapat diperiksa; penghapusan dibatalkan.');
            }
        }
        usort($inventory, fn (array $a, array $b): int => [$a['disk'], $a['path']] <=> [$b['disk'], $b['path']]);

        $subscriptionState = [
            'grants' => $userIds === [] ? [] : DB::table('owner_subscription_grants')
                ->whereIn('owner_user_id', $userIds)->orderBy('id')->get([
                    'id', 'owner_user_id', 'slots', 'starts_at', 'ends_at', 'status', 'reason', 'created_by_user_id', 'updated_by_user_id',
                ])->map(fn ($row) => (array) $row)->all(),
            'audits' => $userIds === [] ? [] : DB::table('owner_subscription_audits')
                ->where(fn ($query) => $query
                    ->whereIn('owner_user_id', $userIds)->orWhereIn('actor_user_id', $userIds))
                ->orderBy('id')->get([
                    'id', 'actor_user_id', 'owner_user_id', 'grant_id', 'action', 'before_state', 'after_state', 'reason', 'occurred_at',
                ])->map(fn ($row) => (array) $row)->all(),
        ];

        $attendanceSelfieFiles = collect($inventory)->filter(fn (array $file): bool => str_starts_with($file['path'], 'attendance/stores/'))->all();

        return ['table_counts' => $counts, 'file_inventory' => $inventory,
            'attendance_records_by_user' => $attendanceRecordsByUser,
            'attendance_selfie_files' => count($attendanceSelfieFiles),
            'attendance_selfie_bytes' => array_sum(array_column($attendanceSelfieFiles, 'size')),
            'target_avatar_files' => $avatars, 'subscription_state' => $subscriptionState];
    }

    /** @param list<int> $storeIds @param list<int> $userIds
     *  @return list<array{string,string}>
     */
    private function cleanupDirectories(array $storeIds, array $userIds, string $mediaDisk): array
    {
        $directories = [];
        foreach ($storeIds as $storeId) {
            $directories[] = [$mediaDisk, "media/stores/{$storeId}"];
            $directories[] = ['local', "payment-evidence/stores/{$storeId}"];
            $directories[] = ['local', "attendance/stores/{$storeId}"];
            $directories[] = ['local', "imports/stores/{$storeId}"];
        }
        foreach ($userIds as $userId) {
            $directories[] = ['local', "member-avatars/users/{$userId}"];
        }

        return $directories;
    }

    /** @return list<string> */
    private function validAttendanceDirectories(mixed $directories): array
    {
        if (! is_array($directories)) {
            throw new \RuntimeException('Manifest selfie absensi tidak valid.');
        }

        foreach ($directories as $directory) {
            if (! is_string($directory) || preg_match('#^attendance/stores/[1-9][0-9]*/[0-9a-fA-F-]{36}$#', $directory) !== 1) {
                throw new \RuntimeException('Path selfie absensi pada manifest tidak valid.');
            }
        }

        return array_values(array_unique($directories));
    }

    /** @return list<int> */
    private function validIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            throw new \RuntimeException('Manifest pembersihan tidak valid.');
        }
        foreach ($ids as $id) {
            if (! is_int($id) || $id < 1) {
                throw new \RuntimeException('ID pada manifest pembersihan tidak valid.');
            }
        }

        return array_values(array_unique($ids));
    }
}
