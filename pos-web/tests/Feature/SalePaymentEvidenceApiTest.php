<?php

use App\Models\SalePaymentEvidence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Storage::fake('local');
    $this->store = makeStore();
    $this->cashier = makeMember($this->store, 'cashier');
    $this->otherCashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($this->cashier);
});

function paymentEvidenceSale(int $storeId, int $cashierId, string $device = 'test-device', string $method = 'qris', bool $synced = true): string
{
    $id = (string) Str::uuid();
    DB::table('sales')->insert([
        'id' => $id, 'store_id' => $storeId, 'number' => 'EVIDENCE-'.Str::random(10),
        'subtotal' => 18000, 'total' => 18000, 'paid' => 18000,
        'payment_method' => $method, 'status' => 'completed',
        'created_by_user_id' => $cashierId, 'origin_device' => $device,
        'created_at' => ms(), 'updated_at' => ms(),
    ]);
    if ($synced) {
        DB::table('cashflow_entries')->insert([
            'id' => (string) Str::uuid(), 'store_id' => $storeId,
            'direction' => 'debit', 'amount' => 18000,
            'source' => 'sale', 'source_ref' => $id,
            'created_by_user_id' => $cashierId,
            'occurred_at' => ms(), 'created_at' => ms(), 'updated_at' => ms(),
        ]);
    }

    return $id;
}

function evidencePayload(?string $key = null): array
{
    return [
        'photo' => UploadedFile::fake()->image('receipt.jpg', 320, 320),
        'payment_method' => 'qris', 'amount' => 18000,
        'merchant_reference' => 'BRI-001',
        'idempotency_key' => $key ?? (string) Str::uuid(),
    ];
}

it('stores cashier evidence privately after sale cashflow is accepted', function () {
    $sale = paymentEvidenceSale($this->store->id, $this->cashier->id);
    $response = $this->post("/api/v1/sales/{$sale}/payment-evidence", evidencePayload(), ['X-Device-Id' => 'test-device'])
        ->assertCreated()->assertJsonPath('status', 'pending');

    $evidence = SalePaymentEvidence::findOrFail($response->json('id'));
    expect($evidence->store_id)->toBe($this->store->id)
        ->and($evidence->sale_id)->toBe($sale)
        ->and($evidence->uploaded_by_user_id)->toBe($this->cashier->id)
        ->and($evidence->file_path)->toStartWith('payment-evidence/stores/'.$this->store->id.'/');
    Storage::disk('local')->assertExists($evidence->file_path);
    expect($response->json())->not->toHaveKey('file_path');
});

it('accepts exact retries but refuses reused keys with changed metadata', function () {
    $sale = paymentEvidenceSale($this->store->id, $this->cashier->id);
    $key = (string) Str::uuid();
    $url = "/api/v1/sales/{$sale}/payment-evidence";
    $firstPayload = evidencePayload($key);
    $first = $this->post($url, $firstPayload, ['X-Device-Id' => 'test-device'])->assertCreated();
    $this->post($url, $firstPayload, ['X-Device-Id' => 'test-device'])->assertOk()->assertJsonPath('id', $first->json('id'));
    $changed = $firstPayload;
    $changed['merchant_reference'] = 'BRI-002';
    $this->post($url, $changed, ['X-Device-Id' => 'test-device'])->assertStatus(409);
    $this->assertDatabaseCount('sale_payment_evidence', 1);
});

it('refuses uploads by another cashier, another store, another device or unsynced sale', function () {
    $sale = paymentEvidenceSale($this->store->id, $this->cashier->id);
    $this->post("/api/v1/sales/{$sale}/payment-evidence", evidencePayload(), ['X-Device-Id' => 'other-device'])
        ->assertForbidden();
    Sanctum::actingAs($this->otherCashier);
    $this->post("/api/v1/sales/{$sale}/payment-evidence", evidencePayload(), ['X-Device-Id' => 'test-device'])
        ->assertForbidden();

    $otherStore = makeStore('Other store');
    $otherOwner = makeMember($otherStore, 'owner');
    Sanctum::actingAs($otherOwner);
    $this->post("/api/v1/sales/{$sale}/payment-evidence", evidencePayload(), ['X-Device-Id' => 'test-device'])
        ->assertForbidden();

    Sanctum::actingAs($this->cashier);
    $unsyncedSale = paymentEvidenceSale($this->store->id, $this->cashier->id, synced: false);
    $this->post("/api/v1/sales/{$unsyncedSale}/payment-evidence", evidencePayload(), ['X-Device-Id' => 'test-device'])
        ->assertUnprocessable();
    $this->assertDatabaseCount('sale_payment_evidence', 0);
});

it('rejects unsuitable method, oversized payload and missing device', function () {
    $sale = paymentEvidenceSale($this->store->id, $this->cashier->id);
    $this->post("/api/v1/sales/{$sale}/payment-evidence", evidencePayload())->assertUnprocessable();
    $invalid = evidencePayload();
    $invalid['payment_method'] = 'cash';
    $this->post("/api/v1/sales/{$sale}/payment-evidence", $invalid, ['X-Device-Id' => 'test-device'])
        ->assertUnprocessable();
    $invalid = evidencePayload();
    $invalid['photo'] = UploadedFile::fake()->create('oversized.jpg', 5000, 'image/jpeg');
    $this->post("/api/v1/sales/{$sale}/payment-evidence", $invalid, ['X-Device-Id' => 'test-device'])
        ->assertUnprocessable();
});

it('accepts proof for one allocated non-cash tender and rejects whole-mixed or mismatched proof', function () {
    $sale = paymentEvidenceSale($this->store->id, $this->cashier->id, method: 'mixed');
    DB::table('sales')->where('id', $sale)->update([
        'paid' => 20000,
        'change_due' => 2000,
        'payment_allocations' => json_encode([
            ['method' => 'cash', 'amount' => 7000],
            ['method' => 'qris', 'amount' => 13000],
        ], JSON_THROW_ON_ERROR),
    ]);
    $url = "/api/v1/sales/{$sale}/payment-evidence";

    $wrong = evidencePayload();
    $wrong['payment_method'] = 'mixed';
    $this->post($url, $wrong, ['X-Device-Id' => 'test-device'])->assertUnprocessable();

    $wrong = evidencePayload();
    $wrong['amount'] = 18000;
    $this->post($url, $wrong, ['X-Device-Id' => 'test-device'])->assertUnprocessable();

    $proof = evidencePayload();
    $proof['amount'] = 13000;
    $this->post($url, $proof, ['X-Device-Id' => 'test-device'])->assertCreated()
        ->assertJsonPath('payment_method', 'qris')->assertJsonPath('amount', 13000);
});
