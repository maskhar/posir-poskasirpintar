<?php

namespace App\Actions\Sale;

use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

/**
 * Retired write action. Historical SaleRefund rows remain queryable for reports;
 * new transaction cancellation must use the audited Void flow.
 */
class IssueRefund
{
    public function handle(
        Sale $sale,
        User $actor,
        int $amount,
        string $method,
        string $reason,
        string $idempotencyKey,
        ?string $cashierSessionId = null,
    ): SaleRefund {
        throw new GoneHttpException('Pembuatan refund baru sudah dinonaktifkan. Gunakan Void transaksi dengan audit persetujuan.');
    }
}
