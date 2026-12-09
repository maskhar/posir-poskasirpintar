<?php

use App\Models\SalePaymentEvidence;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');
    $this->store = makeStore('Toko Pembayaran');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->update(['owner_id' => $this->owner->id]);
});

function webPaymentEvidence(Store $store, User $cashier, array $overrides = []): SalePaymentEvidence
{
    $saleId = (string) Str::uuid();
    DB::table('sales')->insert([
        'id' => $saleId,
        'store_id' => $store->id,
        'number' => 'WEB-EVIDENCE-'.Str::random(8),
        'subtotal' => 18000,
        'total' => 18000,
        'paid' => 18000,
        'payment_method' => 'qris',
        'status' => 'completed',
        'created_by_user_id' => $cashier->id,
        'origin_device' => 'cashier-device',
        'created_at' => ms(),
        'updated_at' => ms(),
    ]);

    $id = (string) Str::uuid();
    $path = "payment-evidence/stores/{$store->id}/{$id}.jpg";
    Storage::disk('local')->put($path, 'receipt bytes');

    return SalePaymentEvidence::query()->create(array_merge([
        'id' => $id,
        'store_id' => $store->id,
        'sale_id' => $saleId,
        'uploaded_by_user_id' => $cashier->id,
        'origin_device' => 'cashier-device',
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'qris',
        'amount' => 18000,
        'merchant_reference' => 'BRI-1234',
        'file_path' => $path,
        'mime_type' => 'image/jpeg',
        'bytes' => 13,
        'sha256' => hash('sha256', 'receipt bytes'),
        'status' => 'pending',
    ], $overrides));
}

it('lists only evidence from the current owners store and never reveals a private path', function () {
    $own = webPaymentEvidence($this->store, makeMember($this->store, 'cashier'));
    $otherStore = makeStore('Toko B');
    webPaymentEvidence($otherStore, makeMember($otherStore, 'cashier'));

    $this->actingAs($this->owner)
        ->get(route('payment-evidence.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('PaymentEvidence/Index')
            ->has('evidences.data', 1)
            ->where('evidences.data.0.id', $own->id)
            ->where('evidences.data.0.amount', 18000)
            ->where('evidences.data.0.photo_url', route('payment-evidence.photo', $own->id))
            ->missing('evidences.data.0.file_path'));
});

it('serves a private image only to the owner of its store', function () {
    $evidence = webPaymentEvidence($this->store, makeMember($this->store, 'cashier'));
    $otherStore = makeStore('Toko B');
    $other = webPaymentEvidence($otherStore, makeMember($otherStore, 'cashier'));

    $this->actingAs($this->owner)
        ->get(route('payment-evidence.photo', $evidence->id))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(route('payment-evidence.photo', $other->id))->assertNotFound();
});

it('requires confirmation and a note before an owner can record merchant verification', function () {
    $evidence = webPaymentEvidence($this->store, makeMember($this->store, 'cashier'));

    $this->actingAs($this->owner)
        ->from(route('payment-evidence.index'))
        ->post(route('payment-evidence.review', $evidence->id), [
            'decision' => 'verified',
            'verification_note' => 'ok',
            'confirm' => false,
        ])
        ->assertSessionHasErrors(['verification_note', 'confirm']);

    $this->assertDatabaseHas('sale_payment_evidence', ['id' => $evidence->id, 'status' => 'pending']);

    $this->post(route('payment-evidence.review', $evidence->id), [
        'decision' => 'verified',
        'verification_note' => 'Dana Rp 18.000 tampak pada BRI Merchant pukul 14:32.',
        'confirm' => true,
    ])->assertRedirect(route('payment-evidence.index', ['status' => 'pending']));

    $this->assertDatabaseHas('sale_payment_evidence', [
        'id' => $evidence->id,
        'status' => 'verified',
        'verified_by_user_id' => $this->owner->id,
        'verification_note' => 'Dana Rp 18.000 tampak pada BRI Merchant pukul 14:32.',
    ]);
    expect($evidence->fresh()->verified_at)->not->toBeNull();

    $this->post(route('payment-evidence.review', $evidence->id), [
        'decision' => 'rejected',
        'verification_note' => 'Tidak boleh menimpa pemeriksaan awal.',
        'confirm' => true,
    ])->assertStatus(409);
});

it('allows the owner to reject a mismatched proof with an audit note', function () {
    $evidence = webPaymentEvidence($this->store, makeMember($this->store, 'cashier'));

    $this->actingAs($this->owner)
        ->post(route('payment-evidence.review', $evidence->id), [
            'decision' => 'rejected',
            'verification_note' => 'Nominal tidak cocok di BCA Merchant.',
            'confirm' => true,
        ])->assertRedirect();

    $this->assertDatabaseHas('sale_payment_evidence', [
        'id' => $evidence->id,
        'status' => 'rejected',
        'verified_by_user_id' => $this->owner->id,
    ]);
});

it('denies cashiers and nonowners all web review routes', function () {
    $cashier = makeMember($this->store, 'cashier');
    $evidence = webPaymentEvidence($this->store, $cashier);
    $anotherOwner = makeMember($this->store, 'owner');

    foreach ([$cashier, $anotherOwner] as $user) {
        $this->actingAs($user)->get(route('payment-evidence.index'))->assertForbidden();
        $this->get(route('payment-evidence.photo', $evidence->id))->assertForbidden();
        $this->post(route('payment-evidence.review', $evidence->id), [
            'decision' => 'verified',
            'verification_note' => 'Tidak berwenang mengubah status.',
            'confirm' => true,
        ])->assertForbidden();
    }

    $otherStore = makeStore('Toko B');
    $other = webPaymentEvidence($otherStore, makeMember($otherStore, 'cashier'));
    $this->actingAs($this->owner)->post(route('payment-evidence.review', $other->id), [
        'decision' => 'verified',
        'verification_note' => 'Tidak boleh mengakses toko lain.',
        'confirm' => true,
    ])->assertNotFound();
    $this->assertDatabaseHas('sale_payment_evidence', ['id' => $evidence->id, 'status' => 'pending']);
});
