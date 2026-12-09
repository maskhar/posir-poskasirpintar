<?php

namespace App\Actions\Sale;

use App\Actions\Sync\WriteEntity;
use App\Models\CashflowCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleRefund;
use App\Models\SaleVoid;
use App\Models\User;
use App\Support\DisplayTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Illuminate\Validation\ValidationException;

/**
 * Membatalkan transaksi dari web. Tiga akibat yang harus konsisten:
 * status transaksi, stok produk, dan buku kas.
 *
 * Ledger-nya di-KOREKSI dengan entri lawan (credit), bukan dengan menghapus
 * entri penjualannya. Jejak "pernah ada penjualan lalu dibatalkan" itu yang
 * dicari saat rekonsiliasi laci kasir; menghapus baris aslinya justru bikin
 * angka sesi kasir yang sudah ditutup tidak bisa dijelaskan.
 */
class VoidSale
{
    public function __construct(private readonly WriteEntity $writer) {}

    public function handle(
        Sale $sale,
        string $reason = 'Dibatalkan oleh Owner.',
        ?User $actor = null,
        ?User $approver = null,
        string $approvalMethod = 'owner_confirmation',
        int $cashReturnedAmount = 0,
    ): SaleVoid
    {
        $actor ??= auth()->user();
        $approver ??= $actor;
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Alasan Void wajib diisi (maksimal 2000 karakter).']);
        }
        if (! in_array($approvalMethod, ['owner_confirmation', 'owner_password'], true)) {
            throw ValidationException::withMessages(['approval_method' => 'Metode persetujuan Void tidak valid.']);
        }

        if ($cashReturnedAmount < 0) {
            throw ValidationException::withMessages(['cash_returned_amount' => 'Nominal uang tunai yang dikembalikan tidak valid.']);
        }

        return DB::transaction(function () use ($sale, $reason, $actor, $approver, $approvalMethod, $cashReturnedAmount): SaleVoid {
            // Serialize void with IssueRefund; both operations must lock the
            // same sale before checking its state or writing a reversal.
            $lockedSale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($lockedSale->status === 'open') {
                throw ValidationException::withMessages([
                    'sale' => 'Open Bill hanya dapat dilanjutkan atau dibatalkan dari perangkat kasir asal.',
                ]);
            }
            if ($lockedSale->status === 'void') {
                $existingVoid = SaleVoid::query()->where('sale_id', $lockedSale->id)->first();
                if ($existingVoid
                    && (int) $existingVoid->actor_user_id === (int) $actor?->id
                    && $existingVoid->approval_method === $approvalMethod
                    && (int) $existingVoid->cash_returned_amount === $cashReturnedAmount
                    && hash_equals($existingVoid->reason, $reason)) {
                    return $existingVoid;
                }

                throw new ConflictHttpException('Transaksi ini sudah dibatalkan dengan catatan berbeda.');
            }
            if (SaleRefund::query()->where('store_id', $lockedSale->store_id)
                ->where('sale_id', $lockedSale->id)->exists()) {
                throw ValidationException::withMessages([
                    'sale' => 'Transaksi ini memiliki riwayat Refund lama. Void tidak dapat dilakukan; hubungi Owner untuk rekonsiliasi manual.',
                ]);
            }

            $this->assertCashReturnedAmount($lockedSale, $cashReturnedAmount);

            $items = SaleItem::query()->where('sale_id', $lockedSale->id)->whereNull('deleted_at')->get();

            $nowMs = DisplayTime::nowMs();
            $this->writer->upsert('sales', [
                'status' => 'void',
                'void_reason' => $reason,
                'voided_at' => $nowMs,
                'voided_by_user_id' => $actor?->id,
                'voided_by_name_snapshot' => $actor?->name ?? 'Pengguna POS',
                'void_approved_by_user_id' => $approver?->id,
                'void_approver_name_snapshot' => $approver?->name ?? 'Owner',
                'void_approval_method' => $approvalMethod,
            ], $lockedSale->id);
            $this->restoreStock($items);
            if ($cashReturnedAmount > 0) {
                $this->writeReversal($lockedSale, $cashReturnedAmount);
            }

            return SaleVoid::query()->create([
                'id' => (string) Str::uuid(),
                'store_id' => $lockedSale->store_id,
                'sale_id' => $lockedSale->id,
                'reason' => $reason,
                'actor_user_id' => $actor?->id,
                'actor_name_snapshot' => $actor?->name ?? 'Pengguna POS',
                'approved_by_user_id' => $approver?->id,
                'approver_name_snapshot' => $approver?->name ?? 'Owner',
                'approval_method' => $approvalMethod,
                'cash_returned_amount' => $cashReturnedAmount,
                'voided_at' => now(),
            ]);
        });
    }

    /** @param  Collection<int,SaleItem>  $items */
    private function restoreStock($items): void
    {
        $products = Product::query()
            ->whereIn('id', $items->pluck('product_id')->filter()->all())
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $product = $products->get($item->product_id);

            // Produk non-track_stock memang tidak menyimpan stok; produk yang
            // sudah dihapus juga dilewati (tombstone-nya tidak perlu dihidupkan).
            if ($product === null || ! $product->track_stock || $product->deleted_at !== null) {
                continue;
            }

            $this->writer->upsert('products', [
                'stock' => (int) $product->stock + (int) $item->qty,
            ], $product->id);
        }
    }

    private function assertCashReturnedAmount(Sale $sale, int $amount): void
    {
        if ($amount === 0) {
            return;
        }

        $cashPaid = $sale->netCashTender();
        if ($cashPaid === 0) {
            throw ValidationException::withMessages([
                'cash_returned_amount' => 'Transaksi ini tidak memiliki bagian tunai. Pengembalian non-tunai dicatat lewat kanal pembayaran asal.',
            ]);
        }

        if ($amount > $cashPaid) {
            throw ValidationException::withMessages([
                'cash_returned_amount' => "Nominal pengembalian tunai tidak boleh melebihi Rp{$cashPaid}.",
            ]);
        }
    }

    private function writeReversal(Sale $sale, int $amount): void
    {
        $category = CashflowCategory::query()
            ->where('type', 'income')
            ->where('is_system', 1)
            ->whereNull('deleted_at')
            ->first();

        $this->writer->upsert('cashflow_entries', [
            'category_id' => $category?->id,
            'session_id' => $sale->session_id,
            'direction' => 'credit', // uang keluar: menganulir pemasukan
            'amount' => $amount,
            'source' => 'sale',
            'source_ref' => $sale->id,
            'note' => "Void {$sale->number}; uang tunai dikembalikan",
            'occurred_at' => DisplayTime::nowMs(),
        ]);
    }
}
