<?php

namespace App\Support;

use App\Models\OwnerSubscriptionGrant;
use App\Models\User;
use Illuminate\Support\Carbon;

class OwnerOutletEntitlements
{
    public const FREE_OUTLETS = 1;
    public const ANNUAL_TERM_MONTHS = 12;

    public function activePaidSlots(User $owner, ?Carbon $at = null): int
    {
        $at ??= now();

        return (int) OwnerSubscriptionGrant::query()
            ->where('owner_user_id', $owner->id)
            ->where('status', 'active')
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>=', $at)
            ->sum('slots');
    }

    public function activeOutletCount(User $owner): int
    {
        return (int) $owner->stores()->wherePivot('role', 'owner')
            ->whereNull('stores.archived_at')->count();
    }

    public function allowedOutlets(User $owner, ?Carbon $at = null): int
    {
        return self::FREE_OUTLETS + $this->activePaidSlots($owner, $at);
    }

    public function canCreate(User $owner, ?Carbon $at = null): bool
    {
        return $this->activeOutletCount($owner) < $this->allowedOutlets($owner, $at);
    }
}
