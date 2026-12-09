<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Immutable audit record for a finalized, server-side refund. */
#[Fillable([
    'id', 'store_id', 'sale_id', 'cashflow_entry_id', 'amount', 'method', 'reason',
    'idempotency_key', 'actor_user_id', 'actor_name_snapshot', 'actor_email_snapshot',
    'approved_by_user_id', 'approver_name_snapshot', 'approver_email_snapshot',
    'stock_restored', 'refunded_at',
])]
class SaleRefund extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'stock_restored' => 'boolean',
            'refunded_at' => 'immutable_datetime',
        ];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function cashflowEntry(): BelongsTo
    {
        return $this->belongsTo(CashflowEntry::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /** Refund history is append-only; tenant purge remains DB-cascade controlled. */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('Refund audit records cannot be changed.');
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        if ($this->exists) {
            throw new LogicException('Refund audit records cannot be deleted.');
        }

        return parent::delete();
    }
}
