<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class DiscountVoucher extends Model
{
    use SoftDeletes;

    protected $table = 'discount_vouchers';

    protected $fillable = [
        'id', 'store_id', 'code', 'name', 'discount_type', 'discount_value', 'min_subtotal',
        'max_discount', 'starts_at', 'ends_at', 'active', 'created_by_user_id', 'deleted_at',
    ];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'discount_value' => 'integer', 'min_subtotal' => 'integer', 'max_discount' => 'integer', 'starts_at' => 'integer', 'ends_at' => 'integer'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
