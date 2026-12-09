<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'id', 'store_id', 'sale_id', 'requested_by_user_id', 'requester_name_snapshot',
    'reason', 'cash_returned_amount', 'status', 'idempotency_key', 'approved_by_user_id',
    'approver_name_snapshot', 'void_id', 'decided_at',
])]
class SaleVoidApprovalRequest extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['decided_at' => 'immutable_datetime', 'cash_returned_amount' => 'integer'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function void(): BelongsTo
    {
        return $this->belongsTo(SaleVoid::class, 'void_id');
    }
}
