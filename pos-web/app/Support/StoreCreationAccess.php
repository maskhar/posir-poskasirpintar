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

    public function canCreate(User $user): bool
    {
        // Until subscription entitlements are implemented and checked here,
        // fail closed for self-service additional outlets. The first free
        // outlet is created only by onboarding; platform admin flows use
        // their own authorization path.
        return $user->isSuperadmin();
    }

    public function creationBlockedMessage(User $user): string
    {
        if ($user->stores()->wherePivot('role', 'cashier')->whereNull('stores.archived_at')->exists()) {
            return 'Akun Kasir tidak dapat membuat outlet. Untuk menjadi Owner, minta Superadmin menghapus akun secara permanen, lalu daftar ulang.';
        }

        if ($user->stores()->wherePivot('role', 'owner')->whereNull('stores.archived_at')->exists()) {
            return 'Paket gratis mencakup 1 outlet. Outlet tambahan memerlukan langganan; fitur langganan belum tersedia.';
        }

        return 'Akun ini tidak memiliki outlet aktif dan tidak dapat dipulihkan otomatis menjadi Owner. Hubungi Superadmin; setelah akun lama dihapus permanen, daftar ulang untuk memulai dari awal.';
    }
}
