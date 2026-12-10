<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Immutable record of manual subscription and platform-price changes. */
class OwnerSubscriptionAudit extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'actor_user_id', 'owner_user_id', 'grant_id', 'action',
        'before_state', 'after_state', 'reason', 'occurred_at',
    ];

    protected function casts(): array
    {
        return ['before_state' => 'array', 'after_state' => 'array', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Subscription audit records are immutable.'));
        static::deleting(fn () => throw new \LogicException('Subscription audit records cannot be deleted.'));
    }
}
