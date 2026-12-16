<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Private, tenant-scoped attendance evidence. Event times are server milliseconds. */
class AttendanceRecord extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'store_id', 'user_id', 'employee_name_snapshot', 'role_snapshot', 'work_date',
        'check_in_at', 'check_in_latitude', 'check_in_longitude', 'check_in_accuracy_m',
        'check_in_distance_m', 'check_in_verification_status', 'check_in_device_recorded_at',
        'check_in_idempotency_key', 'check_in_request_hash', 'check_in_photo_path', 'check_in_photo_sha256',
        'check_out_at', 'check_out_latitude', 'check_out_longitude', 'check_out_accuracy_m',
        'check_out_distance_m', 'check_out_verification_status', 'check_out_device_recorded_at',
        'check_out_idempotency_key', 'check_out_request_hash', 'check_out_photo_path', 'check_out_photo_sha256',
    ];

    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'user_id' => 'integer',
            'check_in_at' => 'integer',
            'check_in_latitude' => 'float',
            'check_in_longitude' => 'float',
            'check_in_accuracy_m' => 'float',
            'check_in_distance_m' => 'float',
            'check_in_device_recorded_at' => 'integer',
            'check_out_at' => 'integer',
            'check_out_latitude' => 'float',
            'check_out_longitude' => 'float',
            'check_out_accuracy_m' => 'float',
            'check_out_distance_m' => 'float',
            'check_out_device_recorded_at' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
