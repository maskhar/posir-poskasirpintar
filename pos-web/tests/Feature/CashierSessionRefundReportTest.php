<?php

use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore('Toko Laporan Tutup Kasir');
    $this->owner = makeMember($this->store, 'owner');
    $this->cashier = makeMember($this->store, 'cashier');
    $this->sessionId = closeReportSession($this->store->id, $this->cashier->id, 'shift-cashier-a');
});

function closeReportSession(int $storeId, int $cashierId, string $id): string
{
    DB::table('cashier_sessions')->insert([
        'id' => $id,
        'store_id' => $storeId,
        'opened_at' => ms(100),
        'closed_at' => null,
        'opening_cash' => 500000,
        'expected_cash' => 0,
        'counted_cash' => null,
        'difference' => null,
        'status' => 'open',
        'opened_by' => 'Kasir Sesi',
        'note' => null,
        'created_by_user_id' => $cashierId,
        'origin_device' => 'device-'.$id,
        'created_at' => ms(100),
        'updated_at' => ms(100),
        'deleted_at' => null,
        'sync_version' => 0,
    ]);

    return $id;
}

/** @return array{id:string,cashflow_id:string} */
function closeReportRefund(int $storeId, int $actorId, ?string $sessionId, string $method, int $amount): array
{
    $saleId = (string) Str::uuid();
    $cashflowId = (string) Str::uuid();
    $refundId = (string) Str::uuid();
    $now = now();

    DB::table('sales')->insert([
        'id' => $saleId,
        'store_id' => $storeId,
        'session_id' => $sessionId,
        'number' => 'CLS-'.Str::random(7),
        'subtotal' => $amount,
        'discount' => 0,
        'tax' => 0,
        'total' => $amount,
        'paid' => $amount,
        'change_due' => 0,
        'payment_method' => 'cash',
        'status' => 'completed',
        'created_by_user_id' => $actorId,
        'origin_device' => 'device-close-report',
        'created_at' => ms(110),
        'updated_at' => ms(110),
        'deleted_at' => null,
        'sync_version' => 0,
    ]);

    DB::table('cashflow_entries')->insert([
        'id' => $cashflowId,
        'store_id' => $storeId,
        'category_id' => null,
        'session_id' => $sessionId,
        'direction' => 'credit',
        'amount' => $amount,
        'source' => 'sale',
        'source_ref' => $saleId,
        'note' => 'Refund '.$saleId,
        'occurred_at' => ms(120),
        'created_by_user_id' => $actorId,
        'origin_device' => 'device-close-report',
        'created_at' => ms(120),
        'updated_at' => ms(120),
        'deleted_at' => null,
        'sync_version' => 0,
    ]);

    DB::table('sale_refunds')->insert([
        'id' => $refundId,
        'store_id' => $storeId,
        'sale_id' => $saleId,
        'cashflow_entry_id' => $cashflowId,
        'amount' => $amount,
        'method' => $method,
        'reason' => 'Item dikembalikan',
        'idempotency_key' => (string) Str::uuid(),
        'actor_user_id' => $actorId,
        'actor_name_snapshot' => 'Kasir Uji',
        'actor_email_snapshot' => 'kasir@example.test',
        'approved_by_user_id' => $actorId,
        'approver_name_snapshot' => 'Owner Uji',
        'approver_email_snapshot' => 'owner@example.test',
        'stock_restored' => false,
        'refunded_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return ['id' => $refundId, 'cashflow_id' => $cashflowId];
}

it('returns session-linked refunds and amounts for the assigned cashier', function () {
    $cash = closeReportRefund($this->store->id, $this->owner->id, $this->sessionId, 'cash', 5000);
    $transfer = closeReportRefund($this->store->id, $this->owner->id, $this->sessionId, 'transfer', 3000);
    $unassigned = closeReportRefund($this->store->id, $this->owner->id, null, 'cash', 9000);

    Sanctum::actingAs($this->cashier);
    $response = $this->getJson("/api/v1/cashier-sessions/{$this->sessionId}/refunds")
        ->assertOk()
        ->assertJsonPath('session_id', $this->sessionId)
        ->assertJsonPath('total_amount', 8000)
        ->assertJsonPath('cash_amount', 5000)
        ->assertJsonCount(2, 'refunds');

    $ids = collect($response->json('refunds'))->pluck('id')->all();
    expect($ids)->toContain($cash['id']);
    expect($ids)->toContain($transfer['id']);
    expect($ids)->not->toContain($unassigned['id']);
});

it('retains the actor snapshot for historical refunds in a cashier session report', function () {
    closeReportRefund($this->store->id, $this->owner->id, $this->sessionId, 'cash', 5000);

    Sanctum::actingAs($this->cashier);
    $this->getJson("/api/v1/cashier-sessions/{$this->sessionId}/report")
        ->assertOk()
        ->assertJsonPath('refunds.0.actor_name_snapshot', 'Kasir Uji')
        ->assertJsonPath('refunds.0.reason', 'Item dikembalikan');
});

it('allows the Owner to read a session report but blocks a cashier from another session', function () {
    $this->actingAs($this->owner)
        ->getJson("/api/v1/cashier-sessions/{$this->sessionId}/refunds")
        ->assertOk();

    $otherSessionId = closeReportSession($this->store->id, $this->owner->id, 'shift-cashier-b');
    Sanctum::actingAs($this->cashier);
    $this->getJson("/api/v1/cashier-sessions/{$otherSessionId}/refunds")
        ->assertForbidden();
});

it('does not reveal refund data from another store', function () {
    $otherStore = makeStore('Toko Lain');
    $otherCashier = makeMember($otherStore, 'cashier');
    $otherSessionId = closeReportSession($otherStore->id, $otherCashier->id, 'shift-other-store');
    closeReportRefund($otherStore->id, $otherCashier->id, $otherSessionId, 'cash', 12345);

    Sanctum::actingAs($this->cashier);
    $this->getJson("/api/v1/cashier-sessions/{$otherSessionId}/refunds")
        ->assertNotFound();
});

it('reports tender portions as net received amounts for a split sale', function () {
    Sanctum::actingAs($this->cashier);
    DB::table('sales')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id, 'session_id' => $this->sessionId,
        'number' => 'SPLIT-SESSION-001', 'subtotal' => 18000, 'discount' => 0, 'tax' => 0,
        'total' => 18000, 'paid' => 20000, 'change_due' => 2000, 'payment_method' => 'mixed',
        'payment_allocations' => json_encode([
            ['method' => 'cash', 'amount' => 7000], ['method' => 'qris', 'amount' => 13000],
        ], JSON_THROW_ON_ERROR),
        'status' => 'completed', 'sold_at' => ms(200), 'created_by_user_id' => $this->cashier->id,
        'origin_device' => 'device-'.$this->sessionId, 'created_at' => ms(200), 'updated_at' => ms(200),
        'deleted_at' => null, 'sync_version' => 0,
    ]);

    $this->getJson("/api/v1/cashier-sessions/{$this->sessionId}/report")
        ->assertOk()->assertJsonPath('summary.payment_methods.cash', 5000)
        ->assertJsonPath('summary.payment_methods.qris', 13000)
        ->assertJsonPath('transactions.0.payment_allocations.0.method', 'cash');
});

it('groups an unknown legacy payment method under other in the session report', function () {
    Sanctum::actingAs($this->cashier);
    DB::table('sales')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $this->store->id, 'session_id' => $this->sessionId,
        'number' => 'OTHER-SESSION-001', 'subtotal' => 12000, 'discount' => 0, 'tax' => 0,
        'total' => 12000, 'paid' => 12000, 'change_due' => 0, 'payment_method' => 'legacy_wallet',
        'status' => 'completed', 'sold_at' => ms(300), 'created_by_user_id' => $this->cashier->id,
        'origin_device' => 'device-'.$this->sessionId, 'created_at' => ms(300), 'updated_at' => ms(300),
        'deleted_at' => null, 'sync_version' => 0,
    ]);

    $this->getJson("/api/v1/cashier-sessions/{$this->sessionId}/report")
        ->assertOk()
        ->assertJsonPath('summary.payment_methods.other', 12000)
        ->assertJsonPath('summary.payment_methods.cash', 0);
});
