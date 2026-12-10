<?php

namespace App\Support;

use App\Models\User;

class StoreCreationAccess
{
    public function canRecover(User $user): bool
    {
        // A completed account without an active outlet may be a detached
        // cashier. Do not silently turn that existing identity into an Owner.
        // A permanently deleted user can register again and receives the
        // first free outlet through the normal pending-owner onboarding flow.
        return false;
    }

    public function canCreate(User $user, ?OwnerOutletEntitlements $entitlements = null): bool
    {
        // Only established owners can buy/create additional outlets. The
        // first free outlet is created by onboarding, not recovery.
        if (! $user->isActive()
            || ! $user->stores()->wherePivot('role', 'owner')->whereNull('stores.archived_at')->exists()) {
            return false;
        }

        return ($entitlements ?? app(OwnerOutletEntitlements::class))->canCreate($user);
    }

    public function creationBlockedMessage(User $user): string
    {
        if ($user->stores()->wherePivot('role', 'cashier')->whereNull('stores.archived_at')->exists()) {
            return 'Akun Kasir tidak dapat membuat outlet. Untuk menjadi Owner, minta Superadmin menghapus akun secara permanen, lalu daftar ulang.';
        }

        if ($user->stores()->wherePivot('role', 'owner')->whereNull('stores.archived_at')->exists()) {
            return 'Paket gratis mencakup 1 outlet. Outlet tambahan memerlukan langganan aktif. Outlet dan data yang sudah ada tetap dapat digunakan.';
        }

        return 'Akun ini tidak memiliki outlet aktif dan tidak dapat dipulihkan otomatis menjadi Owner. Hubungi Superadmin; setelah akun lama dihapus permanen, daftar ulang untuk memulai dari awal.';
    }
}
