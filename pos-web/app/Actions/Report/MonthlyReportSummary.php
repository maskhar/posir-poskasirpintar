<?php

namespace App\Actions\Report;

use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\SaleVoid;
use App\Support\DisplayTime;
use App\Support\ReportPeriod;
use App\Support\StoreContext;
use Carbon\CarbonImmutable;

/** Canonical, outlet-scoped report values shared by web and Android clients. */
class MonthlyReportSummary
{
    public function __construct(private readonly CashflowDaily $cashflowDaily) {}

    /** @return array<string,mixed> */
    public function handle(ReportPeriod $period): array
    {
        $storeId = StoreContext::id();
        abort_if($storeId === null, 403, 'Toko aktif tidak ditemukan.');

        $days = $period->dayKeys();
        $daily = array_fill_keys($days, [
            'gross' => 0,
            'refunds_confirmed' => 0,
            'net' => 0,
            'completed_orders' => 0,
            'void_count' => 0,
            'void_total' => 0,
        ]);

        $sales = Sale::query()
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->whereBetween('sold_at', [$period->startMs(), $period->endMs()])
            ->orderBy('sold_at')
            ->get(['id', 'total', 'sold_at', 'payment_method', 'payment_allocations', 'change_due']);

        $gross = 0;
        $paymentMix = [];
        foreach ($sales as $sale) {
            $date = DisplayTime::dayKey((int) $sale->sold_at);
            $total = (int) $sale->total;
            $gross += $total;
            if (isset($daily[$date])) {
                $daily[$date]['gross'] += $total;
                $daily[$date]['completed_orders']++;
            }

            foreach ($sale->tenderBreakdown() as $method => $amount) {
                $paymentMix[$method] ??= ['method' => $method, 'count' => 0, 'total' => 0];
                $paymentMix[$method]['count']++;
                $paymentMix[$method]['total'] += (int) $amount;
            }
        }

        // Refund rows are append-only, finalized audit records. No pending state
        // exists server-side; the Android client reports its local queue separately.
        $startUtc = CarbonImmutable::createFromTimestampMs($period->startMs(), 'UTC')->format('Y-m-d H:i:s');
        $endUtc = CarbonImmutable::createFromTimestampMs($period->endMs(), 'UTC')->format('Y-m-d H:i:s');
        $refundRows = SaleRefund::query()
            ->where('store_id', $storeId)
            ->whereBetween('refunded_at', [$startUtc, $endUtc])
            ->orderBy('refunded_at')
            ->get(['amount', 'refunded_at']);

        $refundsConfirmed = 0;
        foreach ($refundRows as $refund) {
            $amount = (int) $refund->amount;
            $refundsConfirmed += $amount;
            $date = DisplayTime::dayKey($refund->refunded_at->getTimestampMs());
            if (isset($daily[$date])) {
                $daily[$date]['refunds_confirmed'] += $amount;
            }
        }

        $voids = SaleVoid::query()
            ->where('store_id', $storeId)
            ->whereBetween('voided_at', [$startUtc, $endUtc])
            ->orderBy('voided_at')
            ->get(['sale_id', 'voided_at']);
        $voidSales = Sale::query()
            ->whereNull('deleted_at')
            ->whereIn('id', $voids->pluck('sale_id')->all())
            ->get(['id', 'total'])
            ->keyBy('id');

        $voidTotal = 0;
        foreach ($voids as $void) {
            $amount = (int) ($voidSales->get($void->sale_id)?->total ?? 0);
            $voidTotal += $amount;
            $date = $void->voided_at?->setTimezone(DisplayTime::zone())->format('Y-m-d');
            if ($date !== null && isset($daily[$date])) {
                $daily[$date]['void_count']++;
                $daily[$date]['void_total'] += $amount;
            }
        }

        foreach ($daily as &$row) {
            $row['net'] = $row['gross'] - $row['refunds_confirmed'];
        }
        unset($row);

        $cashflowDaily = $this->cashflowDaily->handle($period);
        $cashIncome = array_sum($cashflowDaily['income']);
        $cashExpense = array_sum(array_map(static fn (int $amount): int => abs($amount), $cashflowDaily['expense']));

        return [
            'period' => [
                'from' => $period->from->format('Y-m-d'),
                'to' => $period->to->format('Y-m-d'),
                'timezone' => DisplayTime::zone(),
            ],
            'summary' => [
                'gross' => $gross,
                'refunds_confirmed' => $refundsConfirmed,
                'refunds_pending' => 0,
                'net' => $gross - $refundsConfirmed,
                'completed_orders' => $sales->count(),
                'void_count' => $voids->count(),
                'void_total' => $voidTotal,
            ],
            'daily' => array_values(array_map(
                static fn (string $date, array $row): array => ['date' => $date, ...$row],
                array_keys($daily),
                array_values($daily),
            )),
            'payment_mix' => array_values($paymentMix),
            'cashflow' => [
                'income' => $cashIncome,
                'expense' => $cashExpense,
                'net' => $cashIncome - $cashExpense,
                'daily' => array_map(
                    static fn (string $date, int $index): array => [
                        'date' => $date,
                        'income' => (int) ($cashflowDaily['income'][$index] ?? 0),
                        'expense' => abs((int) ($cashflowDaily['expense'][$index] ?? 0)),
                        'net' => (int) ($cashflowDaily['net'][$index] ?? 0),
                    ],
                    $cashflowDaily['days'],
                    array_keys($cashflowDaily['days']),
                ),
            ],
            'generated_at' => DisplayTime::now()->toIso8601String(),
        ];
    }
}
