<?php

namespace App\Support;

use App\Sync\RejectReason;
use App\Sync\SyncRejection;

/** Backward-compatible tender validation and aggregation for synced sales. */
final class SalePaymentAllocation
{
    private const METHODS = ['cash', 'qris', 'transfer', 'edc'];

    /** @param array<string,mixed> $payload */
    public static function assertValid(array $payload): void
    {
        if (! array_key_exists('payment_allocations', $payload) || $payload['payment_allocations'] === null) {
            return; // Legacy APK: payment_method remains the complete tender record.
        }

        $rows = $payload['payment_allocations'];
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 1 || count($rows) > count(self::METHODS)) {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }

        $methods = [];
        $sum = 0;
        $cash = 0;
        $nonCash = 0;
        foreach ($rows as $row) {
            if (! is_array($row)
                || ! is_string($row['method'] ?? null)
                || ! in_array($row['method'], self::METHODS, true)
                || ! is_int($row['amount'] ?? null)
                || $row['amount'] < 1
                || isset($methods[$row['method']])) {
                throw new SyncRejection(RejectReason::InvalidPayload);
            }

            $methods[$row['method']] = true;
            $sum += $row['amount'];
            if ($row['method'] === 'cash') {
                $cash += $row['amount'];
            } else {
                $nonCash += $row['amount'];
            }
        }

        $total = $payload['total'] ?? null;
        $paid = $payload['paid'] ?? null;
        $change = $payload['change_due'] ?? null;
        $expectedMethod = count($methods) > 1 ? 'mixed' : (string) array_key_first($methods);
        if (! is_int($total) || $total < 0
            || ! is_int($paid) || $paid < $total
            || ! is_int($change) || $change !== $paid - $total
            || $sum !== $paid
            || $cash < $change
            || $nonCash > $total
            || ($payload['payment_method'] ?? null) !== $expectedMethod
            || ($payload['status'] ?? null) !== 'completed') {
            throw new SyncRejection(RejectReason::InvalidPayload);
        }
    }

    /** @param mixed $value @return list<array{method:string,amount:int}>|null */
    public static function normalize(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $rows = [];
        foreach ($value as $row) {
            if (! is_array($row) || ! is_string($row['method'] ?? null) || ! is_int($row['amount'] ?? null)) {
                return [['method' => '__invalid__', 'amount' => 0]];
            }
            $rows[] = ['method' => $row['method'], 'amount' => $row['amount']];
        }
        usort($rows, static fn (array $a, array $b): int => $a['method'] <=> $b['method']);

        return $rows;
    }
}
