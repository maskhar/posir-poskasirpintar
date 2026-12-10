<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OwnerSubscriptionGrant extends Model
{
    protected $fillable = [
        'owner_user_id', 'slots', 'starts_at', 'ends_at', 'status', 'reason',
        'created_by_user_id', 'updated_by_user_id', 'revoked_at',
    ];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
