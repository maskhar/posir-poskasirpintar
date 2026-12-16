<?php

namespace App\Policies;

use App\Models\CashierSession;
use App\Models\User;
use App\Policies\Concerns\ChecksStoreOwnership;

/** Web POS may write only its own online sessions; Android-origin sessions stay device-owned. */
class CashierSessionPolicy
{
    use ChecksStoreOwnership;

    public function viewAny(User $user): bool
    {
        return $this->memberOfCurrentStore($user);
    }

    public function create(User $user): bool
    {
        return $this->memberOfCurrentStore($user) && $user->can('pos.use');
    }

    public function view(User $user, CashierSession $session): bool
    {
        return $this->ownsRow($user, $session);
    }

    public function close(User $user, CashierSession $session): bool
    {
        return $this->ownsRow($user, $session)
            && $user->can('pos.use')
            && (int) $session->created_by_user_id === (int) $user->id
            && $session->origin_device === 'web:'.$user->id;
    }
}
