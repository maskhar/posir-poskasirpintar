<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Tenant. Sekaligus "team" untuk spatie/laravel-permission (team_id = store id).
 * Semua entity sync ter-scope ke satu Store.
 */
class Store extends Model
{
    use HasFactory;

    protected $fillable = [
        'owner_id', 'name', 'address', 'phone', 'owner_name', 'logo_path', 'logo_configured',
        'attendance_latitude', 'attendance_longitude', 'attendance_radius_m',
    ];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
            'replacement_store_id' => 'integer',
            'logo_configured' => 'boolean',
            'attendance_latitude' => 'float',
            'attendance_longitude' => 'float',
            'attendance_radius_m' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role')
            ->withTimestamps();
    }
}
