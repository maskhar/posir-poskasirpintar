<?php

namespace App\Support;

use App\Models\User;

class StoreCreationAccess
{
    public function canRecover(User $user): bool
    {
        return (bool) config('platform.public_registration')
            && $user->isActive()
            && ($user->onboarding_status ?? 'completed') === 'completed'
            && ! $user->isSuperadmin()
            && ! $user->must_change_password
            && ! $user->stores()->whereNull('stores.archived_at')->exists();
    }

    public function canCreate(User $user): bool
    {
        return $user->isSuperadmin()
            || $user->stores()->wherePivot('role', 'owner')->whereNull('stores.archived_at')->exists()
            || $this->canRecover($user);
    }
}
