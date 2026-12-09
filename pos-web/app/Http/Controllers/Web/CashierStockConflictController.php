<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\DisplayTime;
use App\Support\StoreContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CashierStockConflictController extends Controller
{
    public function index(): Response
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);

        $conflicts = DB::table('cashier_stock_conflicts')
            ->where('store_id', $store->id)
            ->orderByRaw('CASE WHEN resolved_at IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('recorded_at')
            ->paginate(25)
            ->through(fn ($row) => [
                'id' => $row->id,
                'sale_id' => $row->sale_id,
                'sale_item_id' => $row->sale_item_id,
                'sale_number' => $row->sale_number,
                'product_id' => $row->product_id,
                'product_name' => $row->product_name,
                'qty' => (int) $row->qty,
                'reason' => $row->reason,
                'recorded_at' => DisplayTime::toLocal((int) $row->recorded_at)->format('d/m/Y H:i'),
                'resolved_at' => $row->resolved_at === null ? null : DisplayTime::toLocal((int) $row->resolved_at)->format('d/m/Y H:i'),
                'resolved_by_user_id' => $row->resolved_by_user_id,
                'resolution_note' => $row->resolution_note,
            ]);

        return Inertia::render('StockConflicts/Index', ['conflicts' => $conflicts]);
    }

    public function resolve(Request $request, int $conflict): RedirectResponse
    {
        $store = StoreContext::get() ?? abort(403);
        $this->authorize('update', $store);

        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'resolution_note' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        DB::transaction(function () use ($conflict, $store, $request, $data): void {
            $entry = DB::table('cashier_stock_conflicts')
                ->where('store_id', $store->id)
                ->where('id', $conflict)
                ->lockForUpdate()
                ->first();

            abort_if($entry === null, 404);
            abort_if($entry->resolved_at !== null, 409, 'Konflik ini sudah ditangani.');

            DB::table('cashier_stock_conflicts')
                ->where('store_id', $store->id)
                ->where('id', $conflict)
                ->whereNull('resolved_at')
                ->update([
                    'resolved_at' => DisplayTime::nowMs(),
                    'resolved_by_user_id' => $request->user()->id,
                    'resolution_note' => trim($data['resolution_note']),
                ]);
        });

        return to_route('stock-conflicts.index')->with('success', 'Konflik stok ditandai selesai. Stok tidak berubah otomatis.');
    }
}
