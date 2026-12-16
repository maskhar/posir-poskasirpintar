<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Minimal append-only record of successful Superadmin mutations. */
class PlatformAdminActivity extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'actor_user_id', 'activity_type', 'route_name', 'http_method', 'subject_type',
        'subject_id', 'response_status', 'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Platform admin activity records are immutable.'));
        static::deleting(fn () => throw new LogicException('Platform admin activity records cannot be deleted.'));
    }
}
