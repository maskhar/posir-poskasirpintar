<?php

namespace App\Actions\Report;

use App\Models\Sale;
use App\Support\ReportPeriod;

/**
 * Komposisi metode bayar. Digambar sebagai satu batang bertumpuk, bukan pie:
 * membandingkan panjang segmen jauh lebih mudah daripada membandingkan sudut,
 * dan totalnya tetap terbaca sebagai satu keseluruhan.
 */
class PaymentMix
{
    private const LABELS = [
        'cash' => 'Tunai',
        'qris' => 'QRIS',
        'transfer' => 'Transfer',
        'edc' => 'EDC',
        'mixed' => 'Campuran (data lama)',
        'card' => 'Kartu',
    ];

    /** @return array<string,mixed> */
    public function handle(ReportPeriod $period): array
    {
        $sales = Sale::query()
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->whereBetween('sold_at', [$period->startMs(), $period->endMs()])
            ->get();

        $amounts = [];
        $orders = [];
        foreach ($sales as $sale) {
            foreach ($sale->tenderBreakdown() as $method => $amount) {
                $amounts[$method] = ($amounts[$method] ?? 0) + $amount;
                $orders[$method] = ($orders[$method] ?? 0) + 1;
            }
        }
        arsort($amounts);

        $total = (int) array_sum($amounts);

        return [
            'total' => $total,
            'rows' => array_map(fn (string $method, int $amount) => [
                'method' => $method,
                'label' => self::LABELS[$method] ?? ucfirst($method),
                'orders' => (int) $orders[$method],
                'revenue' => $amount,
                'share' => $total > 0 ? round(($amount / $total) * 100, 1) : 0.0,
            ], array_keys($amounts), array_values($amounts)),
        ];
    }
}
