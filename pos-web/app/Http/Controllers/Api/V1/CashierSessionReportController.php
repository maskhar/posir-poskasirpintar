<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashierSession;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleVoid;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Prefix;

/** Refund rows needed to print an accurate cashier-session close report. */
#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store', 'permission:cashier.session'])]
class CashierSessionReportController extends Controller
{
    #[Get('cashier-sessions/{sessionId}/report')]
    public function report(Request $request, string $sessionId): JsonResponse
    {
        $session = CashierSession::query()->findOrFail($sessionId);
        $this->authorize('view', $session);
        $membership = $request->user()->stores()->whereKey(StoreContext::id())->first();
        abort_unless($membership !== null, 403, 'Akun tidak memiliki akses ke toko aktif.');
        abort_if($membership->pivot->role === 'cashier'
            && (int) $session->created_by_user_id !== (int) $request->user()->id,
            403, 'Kasir hanya dapat melihat laporan sesi miliknya sendiri.');

        $sales = Sale::query()->where('session_id', $session->id)->whereNull('deleted_at')
            ->orderBy('sold_at')->orderBy('number')->get();
        $items = SaleItem::query()->whereIn('sale_id', $sales->pluck('id'))->whereNull('deleted_at')
            ->orderBy('created_at')->get()->groupBy('sale_id');
        $voidsBySale = SaleVoid::query()->whereIn('sale_id', $sales->pluck('id'))->get()->keyBy('sale_id');
        $completed = $sales->where('status', 'completed');
        $payments = array_fill_keys(['cash', 'qris', 'transfer', 'edc', 'mixed', 'other'], 0);
        foreach ($completed as $sale) {
            foreach ($sale->tenderBreakdown() as $method => $amount) {
                $key = array_key_exists($method, $payments) ? $method : 'other';
                $payments[$key] += $amount;
            }
        }
        $refunds = SaleRefund::query()->where('store_id', StoreContext::id())
            ->whereHas('cashflowEntry', fn ($query) => $query->where('session_id', $session->id)->whereNull('deleted_at'))
            ->orderBy('refunded_at')->get(['id', 'sale_id', 'amount', 'method', 'reason', 'actor_name_snapshot', 'refunded_at']);
        $voids = SaleVoid::query()->where('store_id', StoreContext::id())
            ->whereIn('sale_id', $sales->pluck('id'))->orderBy('voided_at')->get();
        $postCloseVoids = $session->closed_at === null ? collect() : $voids->filter(
            fn (SaleVoid $void) => $void->cash_returned_amount > 0
                && $void->voided_at?->getTimestampMs() > (int) $session->closed_at,
        )->values();

        return response()->json([
            'session' => $session,
            'summary' => [
                'orders_count' => $completed->count(),
                'revenue' => (int) $completed->sum('total'),
                'expected_cash' => (int) $session->expected_cash,
                'counted_cash' => $session->counted_cash === null ? null : (int) $session->counted_cash,
                'difference' => $session->difference === null ? null : (int) $session->difference,
                'payment_methods' => $payments,
            ],
            'transactions' => $sales->map(fn (Sale $sale) => [
                ...$sale->attributesToArray(),
                'payment_allocations' => $sale->payment_allocations,
                'items' => ($items->get($sale->id) ?? collect())->map(fn (SaleItem $item) => $item->attributesToArray())->values(),
                'void_audit' => $voidsBySale->has($sale->id) ? [
                    'reason' => $voidsBySale[$sale->id]->reason,
                    'actor_name_snapshot' => $voidsBySale[$sale->id]->actor_name_snapshot,
                    'approver_name_snapshot' => $voidsBySale[$sale->id]->approver_name_snapshot,
                    'approval_method' => $voidsBySale[$sale->id]->approval_method,
                    'cash_returned_amount' => (int) $voidsBySale[$sale->id]->cash_returned_amount,
                    'voided_at' => $voidsBySale[$sale->id]->voided_at?->toIso8601String(),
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
            'voids' => $voids->map(fn (SaleVoid $void) => [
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
            'void_count' => $voids->count(),
            'void_total' => (int) $voids->sum(fn (SaleVoid $void) => $sales->firstWhere('id', $void->sale_id)?->total ?? 0),
            'cash_returned_total' => (int) $voids->sum('cash_returned_amount'),
            'post_close_void_corrections' => $postCloseVoids->map(fn (SaleVoid $void) => [
                'sale_id' => $void->sale_id,
                'amount' => (int) ($sales->firstWhere('id', $void->sale_id)?->total ?? 0),
                'cash_returned_amount' => (int) $void->cash_returned_amount,
                'voided_at' => $void->voided_at?->toIso8601String(),
                'reason' => $void->reason,
                'message' => 'Pengembalian tunai dicatat setelah sesi ditutup; snapshot kas sesi tidak diubah.',
            ])->values(),
            'is_final' => $session->status === 'closed',
        ]);
    }

    #[Get('cashier-sessions/{sessionId}/refunds')]
    public function refunds(Request $request, string $sessionId): JsonResponse
    {
        // StoreScope plus explicit policy check prevents an ID from another
        // tenant being used to discover refund data.
        $session = CashierSession::query()->findOrFail($sessionId);
        $this->authorize('view', $session);
        $membership = $request->user()->stores()->whereKey(StoreContext::id())->first();
        abort_unless($membership !== null, 403, 'Akun tidak memiliki akses ke toko aktif.');
        abort_if($membership->pivot->role === 'cashier'
            && (int) $session->created_by_user_id !== (int) $request->user()->id,
            403, 'Kasir hanya dapat melihat laporan sesi miliknya sendiri.');

        $refunds = SaleRefund::query()
            ->where('store_id', StoreContext::id())
            ->whereHas('cashflowEntry', fn ($query) => $query
                ->where('session_id', $session->id)
                ->whereNull('deleted_at'))
            ->orderBy('refunded_at')
            ->orderBy('id')
            ->get(['id', 'sale_id', 'amount', 'method', 'refunded_at']);

        return response()->json([
            'session_id' => $session->id,
            'refunds' => $refunds->map(fn (SaleRefund $refund) => [
                'id' => $refund->id,
                'sale_id' => $refund->sale_id,
                'amount' => (int) $refund->amount,
                'method' => $refund->method,
                'refunded_at' => $refund->refunded_at?->toIso8601String(),
            ])->values(),
            'total_amount' => (int) $refunds->sum('amount'),
            'cash_amount' => (int) $refunds->where('method', 'cash')->sum('amount'),
        ]);
    }
}
