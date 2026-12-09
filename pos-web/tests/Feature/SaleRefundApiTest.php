<?php

use App\Models\SaleRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore('Toko Refund API');
    $this->owner = makeMember($this->store, 'owner');
    $this->cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($this->owner);
});

function apiRefundSale(int $storeId, array $overrides = []): string
{
    $id = (string) Str::uuid();
    DB::table('sales')->insert(array_merge([
        'id' => $id,
        'store_id' => $storeId,
        'number' => 'API-REFUND-'.Str::random(8),
        'subtotal' => 30000,
        'discount' => 0,
        'tax' => 0,
        'total' => 30000,
        'paid' => 30000,
        'change_due' => 0,
        'payment_method' => 'cash',
        'status' => 'completed',
        'created_at' => ms(),
        'updated_at' => ms(),
    ], $overrides));

    return $id;
}

function apiRefundPayload(array $overrides = []): array
{
    return array_merge([
        'amount' => 12000,
        'method' => 'cash',
        'reason' => 'Item keliru',
        'idempotency_key' => (string) Str::uuid(),
        'password' => 'password',
    ], $overrides);
}

it('retires new refund requests and leaves the transaction and ledger untouched', function () {
    $saleId = apiRefundSale($this->store->id, ['payment_method' => 'mixed']);

    $this->postJson("/api/v1/sales/{$saleId}/refunds", apiRefundPayload())
        ->assertStatus(410)
        ->assertJsonPath('replacement', "/api/v1/sales/{$saleId}/voids");

    $this->assertDatabaseHas('sales', ['id' => $saleId, 'status' => 'completed', 'total' => 30000]);
    $this->assertDatabaseCount('sale_refunds', 0);
    $this->assertDatabaseCount('cashflow_entries', 0);
});

it('does not accept any new refund payload or create duplicate historical rows', function () {
    $saleId = apiRefundSale($this->store->id);
    $payload = apiRefundPayload();
    $url = "/api/v1/sales/{$saleId}/refunds";

    $this->postJson($url, $payload)->assertStatus(410);
    $this->postJson($url, $payload)->assertStatus(410);
    $payload['amount'] = 13000;
    $this->postJson($url, $payload)->assertStatus(410);

    $this->assertDatabaseCount('sale_refunds', 0);
    $this->assertDatabaseCount('cashflow_entries', 0);
});

it('retires refund writes for all authenticated roles and points to audited Void', function () {
    $saleId = apiRefundSale($this->store->id);
    $url = "/api/v1/sales/{$saleId}/refunds";
    $this->postJson($url, apiRefundPayload(['password' => 'wrong']))->assertStatus(410);

    Sanctum::actingAs($this->cashier);
    $this->postJson($url, apiRefundPayload())->assertStatus(410);

    $otherStore = makeStore('Other store');
    $otherOwner = makeMember($otherStore, 'owner');
    Sanctum::actingAs($otherOwner);
    $this->postJson($url, apiRefundPayload())->assertStatus(410);
    $this->assertDatabaseCount('sale_refunds', 0);
});

it('leaves legacy refund history available for reports while write endpoint is retired', function () {
    $saleId = apiRefundSale($this->store->id);
    $cashflowId = (string) Str::uuid();
    DB::table('cashflow_entries')->insert([
        'id' => $cashflowId, 'store_id' => $this->store->id, 'category_id' => null,
        'session_id' => null, 'direction' => 'credit', 'amount' => 12000,
        'source' => 'sale', 'source_ref' => $saleId, 'note' => 'Legacy refund',
        'occurred_at' => ms(), 'created_at' => ms(), 'updated_at' => ms(),
    ]);
    DB::table('sale_refunds')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id,
        'sale_id' => $saleId, 'cashflow_entry_id' => $cashflowId, 'amount' => 12000,
        'method' => 'cash', 'reason' => 'Data lama', 'idempotency_key' => (string) Str::uuid(),
        'actor_user_id' => $this->owner->id, 'actor_name_snapshot' => $this->owner->name,
        'actor_email_snapshot' => $this->owner->email, 'approved_by_user_id' => $this->owner->id,
        'approver_name_snapshot' => $this->owner->name, 'approver_email_snapshot' => $this->owner->email,
        'stock_restored' => false, 'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->assertDatabaseCount('sale_refunds', 1);
    $this->postJson("/api/v1/sales/{$saleId}/refunds", apiRefundPayload())->assertStatus(410);
    $this->assertDatabaseCount('sale_refunds', 1);
});

it('subtracts linked cash refunds from server-derived cashier expected cash', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($this->owner);
    $sessionId = (string) Str::uuid();
    DB::table('cashier_sessions')->insert([
        'id' => $sessionId,
        'store_id' => $this->store->id,
        'opened_at' => ms(10),
        'closed_at' => null,
        'opening_cash' => 100000,
        'expected_cash' => 0,
        'status' => 'open',
        'opened_by' => 'Kasir Shift',
        'created_by_user_id' => $cashier->id,
        'origin_device' => 'cashier-device',
        'created_at' => ms(10),
        'updated_at' => ms(10),
    ]);
    $saleId = apiRefundSale($this->store->id, [
        'session_id' => $sessionId,
        'created_by_user_id' => $cashier->id,
        'origin_device' => 'cashier-device',
        'origin_device_id' => 'cashier-device',
    ]);
    $cashflowId = (string) Str::uuid();
    DB::table('cashflow_entries')->insert([
        'id' => $cashflowId, 'store_id' => $this->store->id, 'category_id' => null,
        'session_id' => $sessionId, 'direction' => 'credit', 'amount' => 5000,
        'source' => 'sale', 'source_ref' => $saleId, 'note' => 'Legacy refund',
        'occurred_at' => ms(50), 'created_at' => ms(50), 'updated_at' => ms(50),
    ]);
    DB::table('sale_refunds')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id,
        'sale_id' => $saleId, 'cashflow_entry_id' => $cashflowId, 'amount' => 5000,
        'method' => 'cash', 'reason' => 'Data refund lama', 'idempotency_key' => (string) Str::uuid(),
        'actor_user_id' => $this->owner->id, 'actor_name_snapshot' => $this->owner->name,
        'actor_email_snapshot' => $this->owner->email, 'approved_by_user_id' => $this->owner->id,
        'approver_name_snapshot' => $this->owner->name, 'approver_email_snapshot' => $this->owner->email,
        'stock_restored' => false, 'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    Sanctum::actingAs($cashier);
    $session = [
        'id' => $sessionId,
        'opened_at' => ms(10),
        'closed_at' => ms(100),
        'opening_cash' => 100000,
        'expected_cash' => 130000,
        'counted_cash' => 125000,
        'difference' => 0,
        'status' => 'closed',
        'opened_by' => 'Kasir Shift',
        'note' => null,
        'created_at' => ms(10),
        'updated_at' => ms(100),
        'deleted_at' => null,
    ];
    $result = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashier_sessions', 'update', $session, 'obx-cash-refund-close')],
    ], ['X-Device-Id' => 'cashier-device'])->assertOk();

    expect($result->json('rejected'))->toContain([
        'id' => 'obx-cash-refund-close', 'reason' => 'forbidden_entity',
    ]);

    $session['expected_cash'] = 125000; // opening + cash sale 30000 - cash refund 5000
    $session['difference'] = 0;
    $result = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashier_sessions', 'update', $session, 'obx-cash-refund-close-valid')],
    ], ['X-Device-Id' => 'cashier-device'])->assertOk();
    expect($result->json('rejected'))->toBe([]);
});
