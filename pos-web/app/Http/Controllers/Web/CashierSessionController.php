<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\CashierSession;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleVoid;
use App\Support\StoreContext;
use App\Support\DisplayTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Riwayat sesi kasir — hanya baca. Sesi dibuka & ditutup di perangkat kasir,
 * jadi web tidak menyediakan aksi tulis apa pun di sini.
 */
class CashierSessionController extends Controller
{
    public function index(Request $request): Response
    {
        // Riwayat web memuat omzet seluruh sesi; sesi kasir di API APK tetap
        // bisa dipakai kasir tanpa memberikan akses laporan ke dashboard web.
        $this->authorize('viewReports', Sale::class);
        $this->authorize('viewAny', CashierSession::class);

        $sessions = CashierSession::query()
            ->whereNull('deleted_at')
            ->when($request->query('status', 'all') !== 'all', fn ($q) => $q->where('status', $request->query('status')))
            ->orderByDesc('opened_at')
            ->paginate(20)
            ->withQueryString();

        // Omzet per sesi dihitung sekali untuk halaman ini saja (bukan N+1
        // per baris).
        $revenue = Sale::query()
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->whereIn('session_id', $sessions->pluck('id'))
            ->groupBy('session_id')
            ->selectRaw('session_id, count(*) as orders, coalesce(sum(total), 0) as revenue')
            ->get()
            ->keyBy('session_id');

        $sessions->getCollection()->transform(function (CashierSession $session) use ($revenue) {
            $row = $revenue->get($session->id);
            $session->setAttribute('orders_count', (int) ($row->orders ?? 0));
            $session->setAttribute('revenue', (int) ($row->revenue ?? 0));

            return $session;
        });

        return Inertia::render('Sessions/Index', [
            'sessions' => $sessions,
            'filters' => ['status' => $request->query('status', 'all')],
        ]);
    }

    public function show(Request $request, CashierSession $session): Response
    {
        $this->authorize('viewReports', Sale::class);
        $this->authorize('view', $session);

        $sales = Sale::query()->where('session_id', $session->id)
            ->whereNull('deleted_at')->orderBy('sold_at')->orderBy('number')->get();
        $items = SaleItem::query()->whereIn('sale_id', $sales->pluck('id'))
            ->whereNull('deleted_at')->orderBy('created_at')->get()->groupBy('sale_id');
        $voids = SaleVoid::query()->whereIn('sale_id', $sales->pluck('id'))->get()->keyBy('sale_id');
        $voidRows = $voids->values();
        $postCloseVoids = $session->closed_at === null ? collect() : $voidRows->filter(
            fn (SaleVoid $void) => $void->cash_returned_amount > 0
                && $void->voided_at?->getTimestampMs() > (int) $session->closed_at,
        )->values();
        $completedSales = $sales->where('status', 'completed');
        $payments = array_fill_keys(['cash', 'qris', 'transfer', 'edc', 'mixed', 'other'], 0);
        foreach ($completedSales as $sale) {
            foreach ($sale->tenderBreakdown() as $method => $amount) {
                $key = array_key_exists($method, $payments) ? $method : 'other';
                $payments[$key] += $amount;
            }
        }
        $refunds = SaleRefund::query()
            ->where('store_id', StoreContext::id())
            ->whereHas('cashflowEntry', fn ($query) => $query->where('session_id', $session->id)->whereNull('deleted_at'))
            ->orderBy('refunded_at')->get();

        return Inertia::render('Sessions/Show', [
            'session' => $session,
            'summary' => [
                'orders_count' => $completedSales->count(),
                'revenue' => (int) $completedSales->sum('total'),
                'expected_cash' => (int) $session->expected_cash,
                'counted_cash' => $session->counted_cash === null ? null : (int) $session->counted_cash,
                'difference' => $session->difference === null ? null : (int) $session->difference,
                'payment_methods' => $payments,
                'void_count' => $voidRows->count(),
                'void_total' => (int) $voidRows->sum(fn (SaleVoid $void) => $sales->firstWhere('id', $void->sale_id)?->total ?? 0),
                'cash_returned_total' => (int) $voidRows->reject(fn (SaleVoid $void) =>
                    $session->closed_at !== null
                    && $void->voided_at?->getTimestampMs() > (int) $session->closed_at,
                )->sum('cash_returned_amount'),
            ],
            'transactions' => $sales->map(fn (Sale $sale) => [
                ...$sale->attributesToArray(),
                'payment_allocations' => $sale->payment_allocations,
                'items' => ($items->get($sale->id) ?? collect())->map(fn (SaleItem $item) => $item->attributesToArray())->values(),
                'void_audit' => $voids->has($sale->id) ? [
                    'reason' => $voids[$sale->id]->reason,
                    'actor_name_snapshot' => $voids[$sale->id]->actor_name_snapshot,
                    'approver_name_snapshot' => $voids[$sale->id]->approver_name_snapshot,
                    'approval_method' => $voids[$sale->id]->approval_method,
                    'cash_returned_amount' => (int) $voids[$sale->id]->cash_returned_amount,
                    'voided_at' => $voids[$sale->id]->voided_at?->toIso8601String(),
                ] : null,
            ])->values(),
            'refunds' => $refunds->map(fn (SaleRefund $refund) => [
                'id' => $refund->id,
                'sale_id' => $refund->sale_id,
                'amount' => (int) $refund->amount,
                'method' => $refund->method,
                'reason' => $refund->reason,
                'actor_name_snapshot' => $refund->actor_name_snapshot,
                'refunded_at' => $refund->refunded_at?->toIso8601String(),
            ])->values(),
            'voids' => $voidRows->map(fn (SaleVoid $void) => [
                'id' => $void->id,
                'sale_id' => $void->sale_id,
                'reason' => $void->reason,
                'actor_name_snapshot' => $void->actor_name_snapshot,
                'approver_name_snapshot' => $void->approver_name_snapshot,
                'approval_method' => $void->approval_method,
                'voided_at' => $void->voided_at?->toIso8601String(),
                'amount' => (int) ($sales->firstWhere('id', $void->sale_id)?->total ?? 0),
                'cash_returned_amount' => (int) $void->cash_returned_amount,
            ])->values(),
            'void_count' => $voidRows->count(),
            'void_total' => (int) $voidRows->sum(fn (SaleVoid $void) => $sales->firstWhere('id', $void->sale_id)?->total ?? 0),
            'post_close_void_corrections' => $postCloseVoids->map(fn (SaleVoid $void) => [
                'sale_id' => $void->sale_id,
                'amount' => (int) ($sales->firstWhere('id', $void->sale_id)?->total ?? 0),
                'cash_returned_amount' => (int) $void->cash_returned_amount,
                'voided_at' => $void->voided_at?->toIso8601String(),
                'reason' => $void->reason,
                'message' => 'Pengembalian tunai dicatat setelah sesi ditutup; snapshot kas sesi tidak diubah.',
            ])->values(),
            'is_final' => $session->status === 'closed',
            'report_pdf_url' => $session->status === 'closed' && $session->closed_at !== null
                ? route('sessions.pdf', $session)
                : null,
        ]);
    }

    public function downloadPdf(Request $request, CashierSession $session): SymfonyResponse
    {
        $this->authorize('viewReports', Sale::class);
        $this->authorize('view', $session);
        abort_unless($session->status === 'closed' && $session->closed_at !== null, 409,
            'PDF final tersedia setelah sesi kasir ditutup dan tersinkron.');

        $store = StoreContext::get() ?? abort(403, 'Outlet aktif tidak ditemukan.');
        $sales = Sale::query()->where('session_id', $session->id)
            ->whereNull('deleted_at')->orderBy('sold_at')->orderBy('number')->get();
        $items = SaleItem::query()->whereIn('sale_id', $sales->pluck('id'))
            ->whereNull('deleted_at')->orderBy('created_at')->get()->groupBy('sale_id');
        $voids = SaleVoid::query()->where('store_id', $store->id)
            ->whereIn('sale_id', $sales->pluck('id'))->orderBy('voided_at')->get()->keyBy('sale_id');
        $refunds = SaleRefund::query()->where('store_id', $store->id)
            ->whereHas('cashflowEntry', fn ($query) => $query->where('session_id', $session->id)->whereNull('deleted_at'))
            ->orderBy('refunded_at')->get();

        $completedSales = $sales->where('status', 'completed');
        $paymentLabels = [
            'cash' => 'Tunai', 'qris' => 'QRIS', 'transfer' => 'Transfer',
            'edc' => 'EDC', 'card' => 'Kartu', 'mixed' => 'Campuran', 'other' => 'Lainnya',
        ];
        $payments = array_fill_keys(['cash', 'qris', 'transfer', 'edc', 'mixed', 'other'], 0);
        foreach ($completedSales as $sale) {
            foreach ($sale->tenderBreakdown() as $method => $amount) {
                $key = array_key_exists($method, $payments) ? $method : 'other';
                $payments[$key] += $amount;
            }
        }

        $transactions = $sales->map(function (Sale $sale) use ($items, $voids, $paymentLabels): array {
            $void = $voids->get($sale->id);
            return [
                'number' => $sale->number,
                'sold_at' => $sale->sold_at ? DisplayTime::toLocal((int) $sale->sold_at)->format('d/m/Y H:i:s') : '—',
                'customer_name' => $sale->customer_name,
                'payment_method' => $paymentLabels[$sale->payment_method] ?? $sale->payment_method,
                'payment_allocations' => $sale->tenderBreakdown(),
                'subtotal' => (int) $sale->subtotal,
                'discount' => (int) $sale->discount,
                'discount_mode' => $sale->discount_mode ?? 'amount',
                'discount_value' => (int) ($sale->discount_value ?? $sale->discount),
                'voucher_code' => $sale->voucher_code,
                'voucher_discount' => (int) ($sale->voucher_discount ?? 0),
                'tax_type' => $sale->tax_type,
                'tax_rate_bps' => (int) ($sale->tax_rate_bps ?? 0),
                'tax' => (int) $sale->tax,
                'rounding_amount' => (int) ($sale->rounding_amount ?? 0),
                'status' => $sale->status === 'void' ? 'VOID' : 'Selesai',
                'total' => (int) $sale->total,
                'items' => ($items->get($sale->id) ?? collect())->map(fn (SaleItem $item): array => [
                    'name' => $item->name_snapshot,
                    'qty' => (int) $item->qty,
                    'line_total' => (int) $item->line_total,
                    'origin' => $item->origin === 'manual' ? 'Input manual' : 'Produk katalog',
                ])->values()->all(),
                'void' => $void ? [
                    'reason' => $void->reason,
                    'actor' => $void->actor_name_snapshot,
                    'approver' => $void->approver_name_snapshot,
                    'approval_method' => $void->approval_method === 'owner_password' ? 'Password Owner' : 'Konfirmasi Owner',
                    'voided_at' => $void->voided_at?->timezone(DisplayTime::zone())->format('d/m/Y H:i:s'),
                    'cash_returned_amount' => (int) $void->cash_returned_amount,
                ] : null,
            ];
        })->all();

        $voidRows = $voids->values();
        $postCloseCorrections = $voidRows->filter(fn (SaleVoid $void): bool =>
            (int) $void->cash_returned_amount > 0
            && $void->voided_at?->getTimestampMs() > (int) $session->closed_at,
        )->map(function (SaleVoid $void) use ($sales): array {
            $sale = $sales->firstWhere('id', $void->sale_id);
            return [
                'sale_number' => $sale?->number ?? $void->sale_id,
                'cash_returned_amount' => (int) $void->cash_returned_amount,
                'voided_at' => $void->voided_at?->timezone(DisplayTime::zone())->format('d/m/Y H:i:s'),
                'reason' => $void->reason,
            ];
        })->values()->all();

        $data = [
            'store' => $store,
            'session' => $session,
            'period' => [
                'opened_at' => DisplayTime::toLocal((int) $session->opened_at)->format('d/m/Y H:i:s'),
                'closed_at' => DisplayTime::toLocal((int) $session->closed_at)->format('d/m/Y H:i:s'),
            ],
            'summary' => [
                'orders_count' => $completedSales->count(),
                'revenue' => (int) $completedSales->sum('total'),
                'payment_methods' => $payments,
                'expected_cash' => (int) $session->expected_cash,
                'counted_cash' => $session->counted_cash === null ? null : (int) $session->counted_cash,
                'difference' => $session->difference === null ? null : (int) $session->difference,
                'void_count' => $voidRows->count(),
                'void_total' => (int) $voidRows->sum(fn (SaleVoid $void) => (int) ($sales->firstWhere('id', $void->sale_id)?->total ?? 0)),
                'cash_returned_total' => (int) $voidRows->reject(fn (SaleVoid $void) =>
                    $void->voided_at?->getTimestampMs() > (int) $session->closed_at,
                )->sum('cash_returned_amount'),
            ],
            'transactions' => $transactions,
            'payment_labels' => $paymentLabels,
            'voids' => $transactions ? array_values(array_filter(array_map(fn (array $sale): ?array => $sale['void'] ? [
                'sale_number' => $sale['number'],
                ...$sale['void'],
                'total' => $sale['total'],
            ] : null, $transactions))) : [],
            'refunds' => $refunds->map(fn (SaleRefund $refund): array => [
                'sale_number' => $sales->firstWhere('id', $refund->sale_id)?->number ?? $refund->sale_id,
                'amount' => (int) $refund->amount,
                'method' => $paymentLabels[$refund->method] ?? $refund->method,
                'reason' => $refund->reason,
                'actor' => $refund->actor_name_snapshot,
                'refunded_at' => $refund->refunded_at?->timezone(DisplayTime::zone())->format('d/m/Y H:i:s'),
            ])->all(),
            'post_close_corrections' => $postCloseCorrections,
            'printed_at' => DisplayTime::now()->format('d/m/Y H:i:s'),
            'format_rupiah' => fn (?int $amount): string => 'Rp '.number_format((int) $amount, 0, ',', '.'),
        ];

        return Pdf::loadView('sessions.report-pdf', $data)
            ->setPaper('a4', 'portrait')
            ->download('laporan-sesi-kasir-'.$session->id.'.pdf');
    }
}
