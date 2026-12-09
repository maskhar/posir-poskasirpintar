<?php

use App\Models\CashflowEntry;
use App\Models\Sale;
use App\Models\SaleItem;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore();
    $this->owner = makeMember($this->store, 'owner');
    $this->cashier = makeMember($this->store, 'cashier');
    $this->product = webProduct($this->store, $this->owner, [
        'name' => 'Kopi Persediaan',
        'price' => 18000,
        'track_stock' => true,
        'stock' => 5,
    ]);
    Sanctum::actingAs($this->cashier);
});

function stockSalePayload(string $id, string $number, int $qty, array $overrides = []): array
{
    return array_merge(openBillPayload([
        'id' => $id,
        'number' => $number,
        'subtotal' => 18000 * $qty,
        'total' => 18000 * $qty,
        'paid' => 18000 * $qty,
        'status' => 'completed',
        'open_bill_label' => null,
        'opened_at' => null,
        'origin_device_id' => null,
        'sold_at' => ms(200),
        'created_at' => ms(200),
        'updated_at' => ms(200),
        'created_by_user_id' => -99,
    ]), $overrides);
}

function stockItemPayload(string $id, string $saleId, string $productId, int $qty, array $overrides = []): array
{
    return array_merge([
        'id' => $id,
        'sale_id' => $saleId,
        'product_id' => $productId,
        'name_snapshot' => 'Kopi Persediaan',
        'price_snapshot' => 18000,
        'qty' => $qty,
        'discount' => 0,
        'line_total' => 18000 * $qty,
        'created_at' => ms(201),
        'updated_at' => ms(201),
        'created_by_user_id' => -99,
    ], $overrides);
}

function stockCashflowPayload(string $id, string $saleId, string $number, int $qty, array $overrides = []): array
{
    return array_merge([
        'id' => $id,
        // Local system-sales category is device-local, not a server UUID.
        'category_id' => 'category-only-on-device',
        'session_id' => null,
        'direction' => 'debit',
        'amount' => 18000 * $qty,
        'source' => 'sale',
        'source_ref' => $saleId,
        'note' => "Penjualan {$number}",
        'occurred_at' => ms(200),
        'created_at' => ms(202),
        'updated_at' => ms(202),
        'created_by_user_id' => -99,
    ], $overrides);
}

it('derives cashier stock from completed sale once, stamps actor and accepts exact network retry', function () {
    $sale = stockSalePayload('sale-stock-1', 'POS-STOCK-001', 2);
    $item = stockItemPayload('item-stock-1', $sale['id'], $this->product->id, 2);
    $cashflow = stockCashflowPayload('cashflow-stock-1', $sale['id'], $sale['number'], 2);
    $changes = [
        envelope('sales', 'insert', $sale, 'outbox-stock-sale'),
        envelope('sale_items', 'insert', $item, 'outbox-stock-item'),
        envelope('cashflow_entries', 'insert', $cashflow, 'outbox-stock-ledger'),
    ];

    $this->postJson('/api/v1/sync/push', ['changes' => $changes], ['X-Device-Id' => 'device-stock-1'])
        ->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock' => 3]);
    $this->assertDatabaseHas('cashier_sale_stock_movements', [
        'store_id' => $this->store->id, 'sale_id' => $sale['id'], 'product_id' => $this->product->id, 'qty' => 2,
    ]);
    expect(Sale::findOrFail($sale['id'])->created_by_user_id)->toBe($this->cashier->id)
        ->and(SaleItem::findOrFail($item['id'])->created_by_user_id)->toBe($this->cashier->id)
        ->and(CashflowEntry::findOrFail($cashflow['id'])->created_by_user_id)->toBe($this->cashier->id)
        ->and(CashflowEntry::findOrFail($cashflow['id'])->category_id)->toBeNull();

    // HTTP response can be lost after commit. Exact envelope ids must ack
    // without writing stock a second time or regressing a progressed row.
    $this->postJson('/api/v1/sync/push', ['changes' => $changes], ['X-Device-Id' => 'device-stock-1'])
        ->assertOk()->assertJsonPath('rejected', []);
    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock' => 3]);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 1);
});

it('does not consume stock or create revenue if cashier sale items are incomplete', function () {
    $sale = stockSalePayload('sale-incomplete', 'POS-STOCK-002', 2);
    $item = stockItemPayload('item-incomplete', $sale['id'], $this->product->id, 1);
    $cashflow = stockCashflowPayload('cashflow-incomplete', $sale['id'], $sale['number'], 2);

    $result = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', $sale, 'outbox-incomplete-sale'),
        envelope('sale_items', 'insert', $item, 'outbox-incomplete-item'),
        envelope('cashflow_entries', 'insert', $cashflow, 'outbox-incomplete-cashflow'),
    ]], ['X-Device-Id' => 'device-stock-1'])->assertOk();

    expect($result->json('rejected'))->toContain(['id' => 'outbox-incomplete-cashflow', 'reason' => 'invalid_payload']);
    $this->assertDatabaseMissing('cashflow_entries', ['id' => $cashflow['id']]);
    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock' => 5]);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 0);
});

it('uses final open-bill item snapshot rather than earlier held items', function () {
    $device = 'device-stock-open';
    $saleId = 'sale-stock-open';
    $number = 'POS-STOCK-OPEN';
    $hold = stockSalePayload($saleId, $number, 1, [
        'status' => 'open',
        'paid' => 0,
        'origin_device_id' => $device,
        'open_bill_label' => 'Meja 1',
        'opened_at' => ms(100),
        'sold_at' => null,
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ]);
    $heldItem = stockItemPayload('item-stock-held', $saleId, $this->product->id, 1, [
        'created_at' => ms(100), 'updated_at' => ms(100),
    ]);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', $hold, 'outbox-hold-sale'),
        envelope('sale_items', 'insert', $heldItem, 'outbox-hold-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock' => 5]);

    $complete = array_merge($hold, [
        'status' => 'completed', 'subtotal' => 36000, 'total' => 36000,
        'paid' => 36000, 'sold_at' => ms(200), 'updated_at' => ms(200),
    ]);
    $newItem = stockItemPayload('item-stock-final', $saleId, $this->product->id, 2);
    $cashflow = stockCashflowPayload('cashflow-stock-open', $saleId, $number, 2);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'update', $complete, 'outbox-complete-sale'),
        envelope('sale_items', 'delete', ['id' => $heldItem['id'], 'deleted_at' => ms(201)], 'outbox-delete-held'),
        envelope('sale_items', 'insert', $newItem, 'outbox-final-item'),
        envelope('cashflow_entries', 'insert', $cashflow, 'outbox-final-ledger'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock' => 3]);
    $this->assertDatabaseHas('cashier_sale_stock_movements', [
        'sale_id' => $saleId, 'product_id' => $this->product->id, 'qty' => 2,
    ]);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 1);
});

it('keeps offline sales and displays negative-stock conflict to the owner', function () {
    foreach ([1, 2, 3] as $index) {
        $cashier = $index === 1 ? $this->cashier : makeMember($this->store, 'cashier');
        Sanctum::actingAs($cashier);
        $device = "device-stock-{$index}";
        $sale = stockSalePayload("sale-stock-{$index}", "POS-STOCK-00{$index}", 2);

        $this->postJson('/api/v1/sync/push', ['changes' => [
            envelope('sales', 'insert', $sale, "outbox-multi-sale-{$index}"),
            envelope('sale_items', 'insert', stockItemPayload("item-stock-{$index}", $sale['id'], $this->product->id, 2), "outbox-multi-item-{$index}"),
            envelope('cashflow_entries', 'insert', stockCashflowPayload("cashflow-stock-{$index}", $sale['id'], $sale['number'], 2), "outbox-multi-ledger-{$index}"),
        ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    }

    $this->assertDatabaseHas('products', ['id' => $this->product->id, 'stock' => -1]);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 3);

    $this->actingAs($this->owner, 'web')->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Dashboard')
            ->where('inventory.negative_stock', 1));
});

it('shows only current store stock reconciliation conflicts on owner dashboard', function () {
    $otherStore = makeStore();

    foreach ([$this->store->id, $otherStore->id] as $index => $storeId) {
        DB::table('cashier_stock_conflicts')->insert([
            'store_id' => $storeId,
            'sale_id' => "sale-conflict-{$index}",
            'sale_item_id' => "item-conflict-{$index}",
            'product_id' => null,
            'product_name' => 'Produk dihapus',
            'reason' => 'missing_product',
            'qty' => 1,
            'sale_number' => "POS-CONFLICT-{$index}",
            'recorded_at' => ms(200),
        ]);
    }

    $this->actingAs($this->owner, 'web')->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Dashboard')
            ->where('inventory.stock_conflicts', 1));
});
