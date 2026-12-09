<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sale\VoidSale;
use App\Http\Controllers\Controller;
use App\Models\Sale;
use App\Models\SaleVoid;
use App\Models\SaleVoidApprovalRequest;
use App\Models\SaleRefund;
use App\Models\User;
use App\Support\StoreContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Online Owner-approved Void flow for POS clients. */
#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store'])]
class SaleVoidController extends Controller
{
    #[Post('sales/{saleId}/void-approval-requests')]
    #[Middleware(['throttle:5,1'])]
    public function requestApproval(Request $request, string $saleId): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'cash_returned_amount' => ['sometimes', 'integer', 'min:0'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $data['cash_returned_amount'] = (int) ($data['cash_returned_amount'] ?? 0);
        $actor = $request->user();
        $storeId = StoreContext::id();
        $membership = $actor->stores()->whereKey($storeId)->first();
        abort_unless($membership && $membership->pivot->role === 'cashier', 403,
            'Permintaan persetujuan hanya tersedia untuk akun Kasir.');

        $approval = DB::transaction(function () use ($data, $actor, $storeId, $saleId): SaleVoidApprovalRequest {
            $sale = Sale::query()->whereKey($saleId)->where('store_id', $storeId)->lockForUpdate()->firstOrFail();
            abort_unless($sale->status === 'completed' && $sale->deleted_at === null, 422,
                'Hanya transaksi selesai yang dapat diajukan untuk Void.');
            abort_unless((int) $sale->created_by_user_id === (int) $actor->id, 403,
                'Kasir hanya dapat meminta Void untuk transaksi miliknya sendiri.');
            abort_if(SaleRefund::query()->where('sale_id', $sale->id)->exists(), 422,
                'Transaksi dengan riwayat refund tidak dapat diajukan untuk Void.');
            $this->assertCashReturnedAmount($sale, $data['cash_returned_amount']);

            $existing = SaleVoidApprovalRequest::query()
                ->where('store_id', $storeId)->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless((int) $existing->requested_by_user_id === (int) $actor->id
                    && $existing->sale_id === $sale->id
                    && (int) $existing->cash_returned_amount === $data['cash_returned_amount']
                    && hash_equals($existing->reason, trim($data['reason'])), 409,
                    'Kunci permintaan sudah digunakan dengan data berbeda.');

                return $existing;
            }
            abort_if(SaleVoidApprovalRequest::query()->where('sale_id', $sale->id)->where('status', 'pending')->exists(),
                409, 'Permintaan Void transaksi ini masih menunggu Owner.');

            return SaleVoidApprovalRequest::query()->create([
                'id' => (string) Str::uuid(),
                'store_id' => $storeId,
                'sale_id' => $sale->id,
                'requested_by_user_id' => $actor->id,
                'requester_name_snapshot' => $actor->name,
                'reason' => trim($data['reason']),
                'cash_returned_amount' => $data['cash_returned_amount'],
                'status' => 'pending',
                'idempotency_key' => $data['idempotency_key'],
            ]);
        });

        return response()->json($this->approvalPayload($approval), $approval->wasRecentlyCreated ? 201 : 200);
    }

    #[Get('sales/void-approval-requests')]
    public function pendingApprovals(Request $request): JsonResponse
    {
        $this->assertOwnerApprover($request);
        $status = $request->query('status', 'pending');
        abort_unless(in_array($status, ['pending', 'approved', 'rejected'], true), 422);
        $rows = SaleVoidApprovalRequest::query()->where('store_id', StoreContext::id())
            ->where('status', $status)->with('sale:id,number,total,status,customer_name')
            ->orderBy('created_at')->limit(100)->get();

        return response()->json(['requests' => $rows->map(fn (SaleVoidApprovalRequest $row) => $this->approvalPayload($row))->values()]);
    }

    #[Get('sales/void-approval-requests/{requestId}')]
    public function approvalStatus(Request $request, string $requestId): JsonResponse
    {
        $row = SaleVoidApprovalRequest::query()->whereKey($requestId)
            ->where('store_id', StoreContext::id())->firstOrFail();
        $membership = $request->user()->stores()->whereKey(StoreContext::id())->first();
        abort_unless($membership && ($membership->pivot->role === 'owner'
            || (int) $row->requested_by_user_id === (int) $request->user()->id), 403);

        return response()->json($this->approvalPayload($row));
    }

    #[Post('sales/void-approval-requests/{requestId}/approve')]
    #[Middleware(['throttle:10,1'])]
    public function approve(Request $request, string $requestId, VoidSale $voidSale): JsonResponse
    {
        $data = $request->validate(['cash_returned_amount' => ['sometimes', 'integer', 'min:0']]);
        $owner = $this->assertOwnerApprover($request);
        $result = DB::transaction(function () use ($requestId, $owner, $voidSale, $data): array {
            $approval = SaleVoidApprovalRequest::query()->whereKey($requestId)
                ->where('store_id', StoreContext::id())->lockForUpdate()->firstOrFail();
            if ($approval->status === 'approved' && $approval->void_id) {
                $void = SaleVoid::query()->findOrFail($approval->void_id);

                return ['approval' => $approval, 'void' => $void, 'replay' => true];
            }
            abort_unless($approval->status === 'pending', 409, 'Permintaan tidak lagi menunggu persetujuan.');
            $sale = Sale::query()->whereKey($approval->sale_id)->where('store_id', StoreContext::id())->firstOrFail();
            $cashReturnedAmount = (int) ($data['cash_returned_amount'] ?? $approval->cash_returned_amount);
            $this->assertCashReturnedAmount($sale, $cashReturnedAmount);
            $actor = $approval->requestedBy ?? $owner;
            $void = $voidSale->handle($sale, $approval->reason, $actor, $owner, 'owner_confirmation', $cashReturnedAmount);
            $approval->forceFill([
                'status' => 'approved',
                'cash_returned_amount' => $cashReturnedAmount,
                'approved_by_user_id' => $owner->id,
                'approver_name_snapshot' => $owner->name,
                'void_id' => $void->id,
                'decided_at' => now(),
            ])->save();

            return ['approval' => $approval->refresh(), 'void' => $void, 'replay' => false];
        }, attempts: 3);

        return response()->json([
            'request' => $this->approvalPayload($result['approval']),
            'void' => $this->voidPayload($result['void']->sale, $result['void']),
        ], $result['replay'] ? 200 : 201);
    }

    #[Post('sales/void-approval-requests/{requestId}/reject')]
    #[Middleware(['throttle:10,1'])]
    public function reject(Request $request, string $requestId): JsonResponse
    {
        $owner = $this->assertOwnerApprover($request);
        $approval = DB::transaction(function () use ($requestId, $owner): SaleVoidApprovalRequest {
            $row = SaleVoidApprovalRequest::query()->whereKey($requestId)
                ->where('store_id', StoreContext::id())->lockForUpdate()->firstOrFail();
            if ($row->status === 'rejected') {
                return $row;
            }
            abort_unless($row->status === 'pending', 409, 'Permintaan tidak lagi menunggu persetujuan.');
            $row->forceFill([
                'status' => 'rejected',
                'approved_by_user_id' => $owner->id,
                'approver_name_snapshot' => $owner->name,
                'decided_at' => now(),
            ])->save();

            return $row->refresh();
        });

        return response()->json($this->approvalPayload($approval));
    }

    #[Get('sales/{saleId}/voids')]
    public function show(Request $request, string $saleId): JsonResponse
    {
        $sale = Sale::query()->whereKey($saleId)->where('store_id', StoreContext::id())->firstOrFail();
        $membership = $request->user()->stores()->whereKey(StoreContext::id())->first();
        abort_unless($membership !== null, 403, 'Akun tidak memiliki akses ke toko aktif.');
        abort_if($membership->pivot->role === 'cashier'
            && (int) $sale->created_by_user_id !== (int) $request->user()->id,
            403, 'Kasir hanya dapat melihat Void transaksi miliknya sendiri.');
        $void = SaleVoid::query()->where('sale_id', $sale->id)->first();

        return response()->json($void
            ? $this->payload($sale, $void)
            : ['sale_id' => $sale->id, 'status' => $sale->status, 'void' => null]);
    }

    #[Post('sales/{saleId}/voids')]
    #[Middleware(['throttle:5,1'])]
    public function store(Request $request, string $saleId, VoidSale $voidSale): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'approval_method' => ['required', 'in:owner_confirmation,owner_password'],
            'cash_returned_amount' => ['sometimes', 'integer', 'min:0'],
            'owner_password' => ['required_if:approval_method,owner_password', 'prohibited_unless:approval_method,owner_password', 'string', 'max:255'],
        ]);
        $data['cash_returned_amount'] = (int) ($data['cash_returned_amount'] ?? 0);
        $actor = $request->user();
        $store = StoreContext::get() ?? abort(403, 'Toko aktif tidak ditemukan.');
        $membership = $actor->stores()->whereKey($store->id)->first();
        abort_unless($membership !== null, 403, 'Akun tidak memiliki akses ke toko aktif.');

        $method = $data['approval_method'];
        if ($method === 'owner_confirmation') {
            abort_unless($membership->pivot->role === 'owner' && $actor->can('sale.void'), 403,
                'Konfirmasi Void hanya melalui akun Owner. Kasir dapat mengirim permintaan atau menggunakan password Owner.');
            $approver = $actor;
        } else {
            abort_unless($membership->pivot->role === 'cashier', 403,
                'Password Owner hanya dapat digunakan pada permintaan Void dari akun Kasir.');
            $owner = User::query()->whereKey($store->owner_id)->whereNull('deactivated_at')->first();
            if (! $owner || ! $owner->password || ! Hash::check($data['owner_password'], $owner->password)) {
                throw ValidationException::withMessages([
                    'owner_password' => 'Password Owner tidak sesuai.',
                ]);
            }
            $approver = $owner;
        }

        $sale = Sale::query()->whereKey($saleId)->where('store_id', $store->id)->firstOrFail();
        if ($method === 'owner_password') {
            abort_unless((int) $sale->created_by_user_id === (int) $actor->id, 403,
                'Kasir hanya dapat meminta Void untuk transaksi miliknya sendiri.');
        }
        if ($sale->status === 'void') {
            $existing = SaleVoid::query()->where('sale_id', $sale->id)->first();
            if ($existing
                && (int) $existing->actor_user_id === (int) $actor->id
                && $existing->approval_method === $method
                && (int) $existing->cash_returned_amount === $data['cash_returned_amount']
                && hash_equals($existing->reason, trim($data['reason']))) {
                return response()->json($this->payload($sale, $existing));
            }

            throw new ConflictHttpException('Transaksi ini sudah dibatalkan.');
        }

        $this->assertCashReturnedAmount($sale, $data['cash_returned_amount']);
        $void = $voidSale->handle($sale, $data['reason'], $actor, $approver, $method, $data['cash_returned_amount']);

        return response()->json($this->payload($sale->fresh(), $void), 201);
    }

    /** @return array<string,mixed> */
    private function payload(Sale $sale, SaleVoid $void): array
    {
        return $this->voidPayload($sale, $void);
    }

    /** @return array<string,mixed> */
    private function voidPayload(Sale $sale, SaleVoid $void): array
    {
        return [
            'sale_id' => $sale->id,
            'status' => 'void',
            'void' => [
                'id' => $void->id,
                'reason' => $void->reason,
                'actor_name_snapshot' => $void->actor_name_snapshot,
                'approver_name_snapshot' => $void->approver_name_snapshot,
                'approval_method' => $void->approval_method,
                'cash_returned_amount' => (int) $void->cash_returned_amount,
                'voided_at' => $void->voided_at?->toIso8601String(),
            ],
        ];
    }

    private function assertOwnerApprover(Request $request): \App\Models\User
    {
        $user = $request->user();
        $membership = $user->stores()->whereKey(StoreContext::id())->first();
        abort_unless($membership && $membership->pivot->role === 'owner' && $user->can('sale.void'), 403,
            'Persetujuan Void hanya dapat dilakukan oleh Owner outlet.');

        return $user;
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

    /** @return array<string,mixed> */
    private function approvalPayload(SaleVoidApprovalRequest $row): array
    {
        return [
            'id' => $row->id,
            'sale_id' => $row->sale_id,
            'sale' => $row->sale?->only(['id', 'number', 'total', 'status', 'customer_name']),
            'reason' => $row->reason,
            'cash_returned_amount' => (int) $row->cash_returned_amount,
            'status' => $row->status,
            'requester_name_snapshot' => $row->requester_name_snapshot,
            'approver_name_snapshot' => $row->approver_name_snapshot,
            'decided_at' => $row->decided_at?->toIso8601String(),
        ];
    }
}
