<?php

namespace App\Http\Controllers\Web\Admin;

use App\Actions\Store\RotateStore;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminStoreReportLifecycleController extends Controller
{
    private const REPORT_TABLES = [
        'sale_void_approval_requests', 'sale_voids', 'sale_refunds', 'sale_payment_evidence',
        'cashier_sale_stock_movements', 'cashier_stock_conflicts', 'web_pos_idempotency',
        'sync_accepted_envelopes', 'sale_items', 'sales', 'cashflow_entries', 'cashier_sessions',
        'legacy_sync_previews',
    ];

    public function impact(Store $store, RotateStore $rotateStore): JsonResponse
    {
        $counts = $rotateStore->impact($store);

        return response()->json([
            'store_id' => (int) $store->id,
            'store_name' => $store->name,
            'archived' => $store->archived_at !== null,
            'counts' => $counts,
            'impact_fingerprint' => $rotateStore->impactHash($counts),
            'warning' => 'Reset membuat ID outlet baru. Produk, stok, variasi, gambar, anggota, dan pengaturan dipindahkan. Riwayat transaksi, void/refund, sesi kasir, bukti bayar, dan arus kas outlet lama dihapus. Perangkat offline dengan ID lama harus sinkron sebelum reset; antreannya akan ditolak setelah ID lama diarsipkan.',
        ]);
    }

    public function reset(Request $request, Store $store, RotateStore $rotateStore): RedirectResponse
    {
        abort_unless((bool) config('store_lifecycle.destructive_enabled', false), 503, 'Reset data belum diaktifkan.');

        $data = $request->validate([
            'confirmation_name' => ['required', 'string', 'max:255'],
            'confirmation_phrase' => ['required', 'string', 'max:100'],
            'password' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'backup_reference' => ['required', 'string', 'min:8', 'max:255'],
            'impact_fingerprint' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'acknowledge_irreversible' => ['accepted'],
        ]);

        $actor = User::query()->findOrFail($request->user()->id);
        abort_unless($actor->isActive() && $actor->isSuperadmin(), 403);

        if (! hash_equals((string) $store->name, trim($data['confirmation_name']))) {
            throw ValidationException::withMessages(['confirmation_name' => 'Nama toko harus sama persis.']);
        }
        if (! hash_equals('RESET LAPORAN '.$store->id, trim($data['confirmation_phrase']))) {
            throw ValidationException::withMessages([
                'confirmation_phrase' => 'Ketik persis RESET LAPORAN '.$store->id.' untuk melanjutkan.',
            ]);
        }

        $result = $rotateStore->handle(
            $store,
            $actor,
            'report_reset',
            trim($data['reason']),
            trim($data['backup_reference']),
            currentPassword: $data['password'],
            expectedStoreName: trim($data['confirmation_name']),
            expectedImpactHash: $data['impact_fingerprint'],
        );

        abort_unless($result?->replacementStore instanceof Store, 500, 'Outlet baru hasil rotasi tidak ditemukan.');
        $rows = array_sum(array_intersect_key($result->counts, array_flip(self::REPORT_TABLES)));

        return redirect()->route('admin.stores.show', $result->replacementStore)
            ->with('success', "Reset laporan selesai. {$rows} catatan laporan dihapus; katalog dan pengaturan tetap ada. ID outlet baru: {$result->replacementStore->id}.");
    }
}
