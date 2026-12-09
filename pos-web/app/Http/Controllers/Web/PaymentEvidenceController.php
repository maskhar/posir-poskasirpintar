<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\SalePaymentEvidence;
use App\Models\Store;
use App\Support\StoreContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class PaymentEvidenceController extends Controller
{
    public function index(Request $request): Response
    {
        $store = $this->currentOwnerStore($request);
        $status = $request->query('status', 'pending');
        abort_unless(in_array($status, ['pending', 'verified', 'rejected', 'all'], true), 422);

        $query = SalePaymentEvidence::query()
            ->where('sale_payment_evidence.store_id', $store->id)
            ->join('sales', function ($join) use ($store): void {
                $join->on('sales.id', '=', 'sale_payment_evidence.sale_id')
                    ->where('sales.store_id', '=', $store->id);
            })
            ->when($status !== 'all', fn ($query) => $query->where('sale_payment_evidence.status', $status))
            ->select([
                'sale_payment_evidence.id',
                'sale_payment_evidence.sale_id',
                'sale_payment_evidence.uploaded_by_user_id',
                'sale_payment_evidence.payment_method',
                'sale_payment_evidence.amount',
                'sale_payment_evidence.merchant_reference',
                'sale_payment_evidence.mime_type',
                'sale_payment_evidence.bytes',
                'sale_payment_evidence.status',
                'sale_payment_evidence.verified_by_user_id',
                'sale_payment_evidence.verified_at',
                'sale_payment_evidence.verification_note',
                'sale_payment_evidence.created_at',
                'sales.number as sale_number',
            ])
            ->orderByRaw("CASE sale_payment_evidence.status WHEN 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('sale_payment_evidence.created_at');

        return Inertia::render('PaymentEvidence/Index', [
            'evidences' => $query->paginate(20)->withQueryString()->through(fn ($entry) => [
                'id' => $entry->id,
                'sale_id' => $entry->sale_id,
                'sale_number' => $entry->sale_number,
                'uploaded_by_user_id' => $entry->uploaded_by_user_id,
                'payment_method' => $entry->payment_method,
                'amount' => (int) $entry->amount,
                'merchant_reference' => $entry->merchant_reference,
                'mime_type' => $entry->mime_type,
                'bytes' => (int) $entry->bytes,
                'status' => $entry->status,
                'verified_by_user_id' => $entry->verified_by_user_id,
                'verified_at' => $entry->verified_at?->timezone(config('app.timezone_display', 'Asia/Jakarta'))->format('d/m/Y H:i'),
                'verification_note' => $entry->verification_note,
                'uploaded_at' => $entry->created_at?->timezone(config('app.timezone_display', 'Asia/Jakarta'))->format('d/m/Y H:i'),
                'photo_url' => route('payment-evidence.photo', $entry->id),
            ]),
            'filters' => ['status' => $status],
        ]);
    }

    public function photo(Request $request, string $evidenceId)
    {
        $store = $this->currentOwnerStore($request);
        $evidence = SalePaymentEvidence::query()
            ->where('store_id', $store->id)
            ->whereKey($evidenceId)
            ->firstOrFail();

        $disk = Storage::disk('local');
        abort_unless($disk->exists($evidence->file_path), 404);

        return response()->file($disk->path($evidence->file_path), [
            'Content-Type' => $evidence->mime_type,
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function review(Request $request, string $evidenceId): RedirectResponse
    {
        $store = $this->currentOwnerStore($request);
        $data = $request->validate([
            'decision' => ['required', 'in:verified,rejected'],
            'verification_note' => ['required', 'string', 'min:5', 'max:2000'],
            'confirm' => ['required', 'accepted'],
        ], [], [
            'verification_note' => 'catatan pemeriksaan',
        ]);

        DB::transaction(function () use ($store, $request, $data, $evidenceId): void {
            $entry = SalePaymentEvidence::query()
                ->where('store_id', $store->id)
                ->whereKey($evidenceId)
                ->lockForUpdate()
                ->firstOrFail();

            abort_if($entry->status !== 'pending', 409, 'Bukti pembayaran ini sudah diperiksa.');

            $entry->forceFill([
                'status' => $data['decision'],
                'verified_by_user_id' => $request->user()->id,
                'verified_at' => now(),
                'verification_note' => trim($data['verification_note']),
            ])->save();
        });

        $message = $data['decision'] === 'verified'
            ? 'Bukti ditandai sudah diperiksa di aplikasi merchant.'
            : 'Bukti ditolak dengan catatan pemeriksaan.';

        return to_route('payment-evidence.index', ['status' => 'pending'])->with('success', $message);
    }

    private function currentOwnerStore(Request $request): Store
    {
        $store = StoreContext::get() ?? abort(403, 'Tidak ada toko aktif.');

        // Payment proof may contain customer/bank details. Platform superadmin
        // is not a substitute for the merchant Owner when reviewing evidence.
        abort_unless((int) $store->owner_id === (int) $request->user()->id, 403);

        return $store;
    }
}
