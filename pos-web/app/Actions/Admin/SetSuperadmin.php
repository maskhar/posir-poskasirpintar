<?php

namespace App\Actions\Admin;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;

/**
 * Memberi/mencabut role platform `superadmin`.
 *
 * Kenapa pivotnya ditulis langsung, bukan lewat assignRole()?
 *
 * Karena mode teams spatie menjadikan `team_id` bagian dari PRIMARY KEY tabel
 * model_has_roles — kolomnya NOT NULL. Role ini justru hidup di luar toko
 * manapun, jadi assignRole() dengan team id null selalu gagal di level basis
 * data. Yang dipakai di sini adalah sentinel PLATFORM_TEAM: id toko selalu ≥ 1,
 * jadi 0 tidak akan pernah bentrok dengan toko sungguhan.
 *
 * Konsekuensinya, superadmin TIDAK terbaca lewat relasi roles() milik spatie
 * (selalu difilter team aktif) — dan memang tidak dipakai begitu:
 * User::isSuperadmin() menanyakan pivotnya langsung, dan Gate::before
 * meloloskan semua izin sebelum spatie sempat ditanya.
 */
class SetSuperadmin
{
    /** Toko punya id ≥ 1; 0 dipakai sebagai penanda "lintas platform". */
    public const PLATFORM_TEAM = 0;

    public function grant(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $role = $this->lockPlatformRole();
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            DB::table(Config::modelHasRolesTable())->updateOrInsert([
                'role_id' => $role->getKey(),
                'model_type' => $lockedUser->getMorphClass(),
                Config::morphKey() => $lockedUser->getKey(),
                Config::teamForeignKey() => self::PLATFORM_TEAM,
            ]);
        });

        $this->forget();
    }

    public function revoke(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $role = $this->lockPlatformRole();
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $assignments = DB::table(Config::modelHasRolesTable())
                ->where('role_id', $role->getKey())
                ->where('model_type', $lockedUser->getMorphClass())
                ->where(Config::morphKey(), $lockedUser->getKey())
                ->where(Config::teamForeignKey(), self::PLATFORM_TEAM);

            if (! $assignments->exists()) {
                return;
            }

            if ($lockedUser->isActive()) {
                $anotherActiveSuperadmin = DB::table(Config::modelHasRolesTable().' as assignments')
                    ->join('users', 'users.id', '=', 'assignments.'.Config::morphKey())
                    ->where('assignments.role_id', $role->getKey())
                    ->where('assignments.model_type', $lockedUser->getMorphClass())
                    ->where('assignments.'.Config::teamForeignKey(), self::PLATFORM_TEAM)
                    ->where('users.id', '<>', $lockedUser->id)
                    ->whereNull('users.deactivated_at')
                    ->exists();

                if (! $anotherActiveSuperadmin) {
                    throw ValidationException::withMessages([
                        'user' => 'Superadmin aktif terakhir tidak bisa dicabut.',
                    ]);
                }
            }

            $assignments->delete();
        });

        $this->forget();
    }

    /** Serializes grants, revokes, and account deactivation around one role row. */
    private function lockPlatformRole(): object
    {
        $roleModel = Config::roleModel();
        $query = $roleModel::query()
            ->where('name', User::SUPERADMIN_ROLE)
            ->where('guard_name', 'web');

        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE. Make the same row a no-op write before
            // any reads so its database-wide writer lock serializes contenders.
            DB::table((new $roleModel)->getTable())
                ->where('name', User::SUPERADMIN_ROLE)
                ->where('guard_name', 'web')
                ->update(['name' => DB::raw('name')]);

            return $query->firstOrFail();
        }

        return $query->lockForUpdate()->firstOrFail();
    }

    /**
     * isSuperadmin() dimemoize dengan once(); tanpa flush, kode setelah ini di
     * request yang sama masih membaca jawaban lama.
     */
    private function forget(): void
    {
        Once::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
