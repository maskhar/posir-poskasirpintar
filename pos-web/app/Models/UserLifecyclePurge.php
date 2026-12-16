<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Minimal deletion audit and scoped, retriable file-cleanup manifest. */
class UserLifecyclePurge extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'actor_user_id', 'subject_fingerprint', 'store_ids',
        'avatar_user_ids', 'stores_deleted', 'users_deleted', 'media_disk',
        'attendance_photo_directories', 'backup_reference', 'reason', 'status', 'cleanup_error', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'store_ids' => 'array', 'avatar_user_ids' => 'array', 'attendance_photo_directories' => 'array',
            'completed_at' => 'datetime',
        ];
    }
}
