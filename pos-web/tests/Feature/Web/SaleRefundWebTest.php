<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function webRefundSale(int $storeId): string
{
    $id = (string) Str::uuid();
    DB::table('sales')->insert([
        'id' => $id, 'store_id' => $storeId, 'number' => 'WEB-REFUND-'.Str::random(8),
        'subtotal' => 20000, 'discount' => 0, 'tax' => 0, 'total' => 20000,
        'paid' => 20000, 'change_due' => 0, 'payment_method' => 'cash',
        'status' => 'completed', 'created_at' => ms(), 'updated_at' => ms(),
    ]);

    return $id;
}

it('retires new web refund writes with clear Void guidance', function () {
    $store = makeStore('Toko Refund Web');
    $owner = makeMember($store, 'owner');
    $saleId = webRefundSale($store->id);

    $this->actingAs($owner)->post(route('sales.refund', $saleId), [
        'amount' => 7000,
        'method' => 'transfer',
        'reason' => 'Salah pembayaran',
        'idempotency_key' => (string) Str::uuid(),
        'password' => 'password',
    ])->assertStatus(410);

    $this->assertDatabaseCount('sale_refunds', 0);
    $this->assertDatabaseHas('sales', ['id' => $saleId, 'status' => 'completed']);
});

it('retires web refund writes for owners and cashiers without changing legacy data', function () {
    $store = makeStore('Toko Refund Owner');
    $owner = makeMember($store, 'owner');
    $cashier = makeMember($store, 'cashier');
    $saleId = webRefundSale($store->id);
    $payload = [
        'amount' => 5000,
        'method' => 'cash',
        'reason' => 'Pengembalian',
        'idempotency_key' => (string) Str::uuid(),
        'password' => 'password',
    ];

    $this->actingAs($owner)->post(route('sales.refund', $saleId), $payload)
        ->assertStatus(410);
    $this->actingAs($cashier)->post(route('sales.refund', $saleId), $payload)
        ->assertStatus(410);

    $otherStore = makeStore('Toko Lain');
    $otherOwner = makeMember($otherStore, 'owner');
    $this->actingAs($otherOwner)->post(route('sales.refund', $saleId), $payload)->assertStatus(410);
    $this->assertDatabaseCount('sale_refunds', 0);
});
