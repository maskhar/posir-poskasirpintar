<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CashflowEntry;
use App\Models\Sale;
use App\Models\SalePaymentEvidence;
use App\Support\StoreContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\File;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store'])]
class SalePaymentEvidenceController extends Controller
{
    #[Post('sales/{saleId}/payment-evidence')]
    public function store(Request $request, string $saleId): JsonResponse
    {
        $user = $request->user();
        $storeId = StoreContext::id();
        abort_unless($user->stores()->whereKey($storeId)->wherePivot('role', 'cashier')->exists(), 403);

        $data = $request->validate([
            'photo' => ['required', File::image()->types(['jpeg', 'png', 'webp'])->max(4096)],
            'payment_method' => ['required', 'in:qris,transfer,edc'],
            'amount' => ['required', 'integer', 'min:1'],
            'merchant_reference' => ['nullable', 'string', 'max:191'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $device = $request->header('X-Device-Id');
        abort_unless(is_string($device) && $device !== '' && strlen($device) <= 191, 422, 'X-Device-Id wajib dan harus stabil.');

        return DB::transaction(function () use ($user, $storeId, $data, $device, $saleId): JsonResponse {
            $this->assertStoreActiveForWrite((int) $storeId);

        // File evidence belongs to a completed, accepted sale. A client UUID
        // alone must not grant access to another cashier's or store's sale.
        $sale = Sale::query()->whereKey($saleId)->where('store_id', $storeId)
            ->whereNull('deleted_at')->firstOrFail();
        abort_unless($sale->status === 'completed'
            && (int) $sale->created_by_user_id === $user->id
            && $sale->origin_device === $device, 403);
        $allocatedAmount = $sale->payment_allocations !== null
            ? ($sale->tenderBreakdown()[$data['payment_method']] ?? 0)
            : ($sale->payment_method === $data['payment_method'] ? (int) $sale->total : 0);
        abort_unless($allocatedAmount > 0 && $allocatedAmount === (int) $data['amount'], 422,
            'Metode dan nominal harus cocok dengan bagian pembayaran transaksi.');
        abort_unless(CashflowEntry::query()->where('store_id', $storeId)
            ->where('source', 'sale')->where('source_ref', $saleId)
            ->where('direction', 'debit')->where('amount', $sale->total)
            ->where('created_by_user_id', $user->id)->whereNull('deleted_at')->exists(), 422, 'Transaksi belum selesai disinkronkan.');

        $photo = $data['photo'];
        $hash = hash_file('sha256', $photo->getRealPath());
        $prior = SalePaymentEvidence::query()->where('store_id', $storeId)
            ->where('uploaded_by_user_id', $user->id)
            ->where('idempotency_key', $data['idempotency_key'])->first();
        if ($prior !== null) {
            abort_unless($this->sameRequest($prior, $saleId, $device, $data, $hash), 409, 'Kunci unggahan sudah dipakai untuk bukti berbeda.');

            return response()->json($this->response($prior));
        }

        $id = (string) Str::uuid();
        $ext = match ($photo->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => abort(422, 'Jenis gambar tidak didukung.'),
        };
        // Never interpolate the client-controlled sale ID into a filesystem path.
        $path = "payment-evidence/stores/{$storeId}/{$id}.{$ext}";
        abort_unless(Storage::disk('local')->putFileAs(dirname($path), $photo, basename($path)) !== false, 500, 'Gagal menyimpan bukti.');

        try {
            $evidence = SalePaymentEvidence::query()->create([
                'id' => $id,
                'store_id' => $storeId,
                'sale_id' => $saleId,
                'uploaded_by_user_id' => $user->id,
                'origin_device' => $device,
                'idempotency_key' => $data['idempotency_key'],
                'payment_method' => $data['payment_method'],
                'amount' => $data['amount'],
                'merchant_reference' => $data['merchant_reference'] ?? null,
                'file_path' => $path,
                'mime_type' => $photo->getMimeType(),
                'bytes' => $photo->getSize(),
                'sha256' => $hash,
                'status' => 'pending',
            ]);
        } catch (UniqueConstraintViolationException $error) {
            Storage::disk('local')->delete($path);
            $concurrent = SalePaymentEvidence::query()->where('store_id', $storeId)
                ->where('uploaded_by_user_id', $user->id)
                ->where('idempotency_key', $data['idempotency_key'])->first();
            if ($concurrent === null) {
                throw $error;
            }

            abort_unless($this->sameRequest($concurrent, $saleId, $device, $data, $hash), 409, 'Kunci unggahan sudah dipakai untuk bukti berbeda.');

            return response()->json($this->response($concurrent));
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

            return response()->json($this->response($evidence), 201);
        });
    }

    /** Hold store lock through image write + evidence insert so reset cannot leave orphan bytes. */
    private function assertStoreActiveForWrite(int $storeId): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::table('stores')->where('id', $storeId)->update(['archived_at' => DB::raw('archived_at')]);
            $active = DB::table('stores')->where('id', $storeId)->whereNull('archived_at')->exists();
        } else {
            $active = DB::table('stores')->where('id', $storeId)
                ->whereNull('archived_at')->lockForUpdate()->first() !== null;
        }
        abort_unless($active, 403, 'Toko tidak aktif dan tidak menerima bukti pembayaran.');
    }

    private function response(SalePaymentEvidence $evidence): array
    {
        return $evidence->only(['id', 'sale_id', 'status', 'payment_method', 'amount', 'merchant_reference', 'created_at']);
    }

    private function sameRequest(SalePaymentEvidence $evidence, string $saleId, string $device, array $data, string $hash): bool
    {
        return $evidence->sale_id === $saleId
            && $evidence->origin_device === $device
            && $evidence->sha256 === $hash
            && $evidence->payment_method === $data['payment_method']
            && (int) $evidence->amount === (int) $data['amount']
            && $evidence->merchant_reference === ($data['merchant_reference'] ?? null);
    }
}
