<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Immutable audit record for a finalized transaction void. */
#[Fillable([
    'id', 'store_id', 'sale_id', 'reason', 'actor_user_id', 'actor_name_snapshot',
    'approved_by_user_id', 'approver_name_snapshot', 'approval_method', 'cash_returned_amount', 'voided_at',
])]
class SaleVoid extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['voided_at' => 'immutable_datetime', 'cash_returned_amount' => 'integer'];
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** Void audit history is append-only. */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('Void audit records cannot be changed.');
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        if ($this->exists) {
            throw new LogicException('Void audit records cannot be deleted.');
        }

        return parent::delete();
    }
}
