<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Durable audit + retry manifest for tenant-scoped file cleanup. */
class StoreLifecyclePurge extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'store_id', 'actor_user_id', 'replacement_store_id', 'store_name',
        'action', 'status', 'media_disk', 'backup_reference', 'reason',
        'cleanup_error', 'completed_at',
    ];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime'];
    }
}
