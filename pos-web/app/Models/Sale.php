<?php

namespace App\Models;

use App\Models\Scopes\StoreScope;
use App\Observers\SyncObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;

#[ScopedBy([StoreScope::class])]
#[ObservedBy([SyncObserver::class])]
class Sale extends SyncModel
{
    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'subtotal' => 'integer',
            'discount' => 'integer',
            'discount_value' => 'integer',
            'voucher_discount' => 'integer',
            'tax' => 'integer',
            'tax_rate_bps' => 'integer',
            'rounding_amount' => 'integer',
            'total' => 'integer',
            'paid' => 'integer',
            'change_due' => 'integer',
            'payment_allocations' => 'array',
            'opened_at' => 'integer',
            'sold_at' => 'integer',
            'voided_at' => 'integer',
        ]);
    }

    /** Gross amounts handed over by each tender. Null means legacy single-tender sale. */
    public function netCashTender(): int
    {
        $allocations = $this->payment_allocations;
        if (! is_array($allocations)) {
            return $this->payment_method === 'cash'
                ? max(0, min((int) $this->total, (int) $this->paid - max(0, (int) $this->change_due)))
                : 0;
        }

        $cash = collect($allocations)->where('method', 'cash')->sum('amount');

        return max(0, (int) $cash - max(0, (int) $this->change_due));
    }

    /** @return array<string,int> Net received by method, preserving legacy rows. */
    public function tenderBreakdown(): array
    {
        $allocations = $this->payment_allocations;
        if (! is_array($allocations)) {
            return [(string) $this->payment_method => (int) $this->total];
        }

        $breakdown = [];
        foreach ($allocations as $allocation) {
            $method = (string) ($allocation['method'] ?? 'other');
            $amount = (int) ($allocation['amount'] ?? 0);
            if ($method === 'cash') {
                $amount = max(0, $amount - max(0, (int) $this->change_due));
            }
            if ($amount === 0) {
                continue;
            }
            $breakdown[$method] = ($breakdown[$method] ?? 0) + $amount;
        }

        return $breakdown;
    }
}
