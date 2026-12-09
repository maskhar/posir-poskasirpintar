<?php

use App\Models\CashflowCategory;
use App\Models\CashflowEntry;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore();
    $this->owner = makeMember($this->store, 'owner');
    Sanctum::actingAs($this->owner);
});

it('pulls rows newer than the cursor and advances it', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('products', 'insert', productPayload(['id' => 'p1', 'updated_at' => ms(100)]), 'o1'),
            envelope('products', 'insert', productPayload(['id' => 'p2', 'updated_at' => ms(200)]), 'o2'),
        ],
    ])->assertOk();

    $res = $this->getJson('/api/v1/sync/pull?entity=products&since=0')->assertOk();
    expect($res->json('entity'))->toBe('products')
        ->and($res->json('changes'))->toHaveCount(2)
        ->and($res->json('cursor'))->toBe(ms(200));

    // since = cursor → hanya yang lebih baru (kosong)
    $this->getJson('/api/v1/sync/pull?entity=products&since='.ms(200))
        ->assertOk()
        ->assertJsonPath('changes', [])
        ->assertJsonPath('cursor', ms(200));
});

it('includes tombstones in pull', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload(['updated_at' => ms(100)]))],
    ])->assertOk();
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'delete', ['id' => 'prod-1', 'deleted_at' => ms(300)], 'obx-del')],
    ])->assertOk();

    $res = $this->getJson('/api/v1/sync/pull?entity=products&since='.ms(150))->assertOk();
    expect($res->json('changes.0.id'))->toBe('prod-1')
        ->and($res->json('changes.0.deleted_at'))->toBe(ms(300));
});

it('includes barcode_type in pull payloads', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload([
            'barcode' => '8991002101234',
            'barcode_type' => 'EAN13',
        ]))],
    ])->assertOk();

    $row = $this->getJson('/api/v1/sync/pull?entity=products&since=0')->json('changes.0');
    expect($row['barcode'])->toBe('8991002101234')
        ->and($row['barcode_type'])->toBe('EAN13');
});

it('does not leak server-only columns in pull payloads', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload())],
    ])->assertOk();

    $row = $this->getJson('/api/v1/sync/pull?entity=products&since=0')->json('changes.0');
    expect($row)->not->toHaveKey('store_id')
        ->and($row)->not->toHaveKey('origin_device')
        ->and($row)->toHaveKey('dirty')
        ->and($row['dirty'])->toBe(0);
});

it('pulls the additive open bill fields without leaking the server origin', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', openBillPayload())],
    ])->assertOk();

    $row = $this->getJson('/api/v1/sync/pull?entity=sales&since=0')->json('changes.0');

    expect($row['status'])->toBe('open')
        ->and($row['open_bill_label'])->toBe('Beras')
        ->and($row['opened_at'])->toBe(ms(100))
        ->and($row['origin_device_id'])->toBe('device-origin-1')
        ->and($row['sold_at'])->toBeNull()
        ->and($row)->not->toHaveKey('origin_device');
});

it('validates the entity query parameter', function () {
    $this->getJson('/api/v1/sync/pull?entity=widgets&since=0')
        ->assertStatus(422)
        ->assertJsonValidationErrors('entity');
});

it('hides manual cashflow and custom categories from cashier without blocking POS pull', function () {
    foreach ([
        ['id' => 'category-sale', 'name' => 'Penjualan', 'is_system' => 1, 'updated_at' => ms(100)],
        ['id' => 'category-manual', 'name' => 'Pribadi', 'is_system' => 0, 'updated_at' => ms(200)],
    ] as $category) {
        CashflowCategory::withoutGlobalScopes()->forceCreate(array_merge($category, [
            'store_id' => $this->store->id,
            'type' => 'income',
            'sort_order' => 0,
            'created_at' => ms(),
            'sync_version' => 1,
        ]));
    }

    foreach ([
        ['id' => 'entry-sale', 'source' => 'sale', 'updated_at' => ms(300)],
        ['id' => 'entry-manual', 'source' => 'manual', 'updated_at' => ms(400)],
    ] as $entry) {
        CashflowEntry::withoutGlobalScopes()->forceCreate(array_merge($entry, [
            'store_id' => $this->store->id,
            'category_id' => null,
            'direction' => 'debit',
            'amount' => 10000,
            'occurred_at' => ms(),
            'created_at' => ms(),
            'sync_version' => 1,
        ]));
    }

    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);

    $this->getJson('/api/v1/sync/pull?entity=cashflow_entries&since=0')
        ->assertOk()
        ->assertJsonPath('changes.0.id', 'entry-sale')
        ->assertJsonCount(1, 'changes')
        ->assertJsonPath('cursor', ms(300));

    $this->getJson('/api/v1/sync/pull?entity=cashflow_categories&since=0')
        ->assertOk()
        ->assertJsonPath('changes.0.id', 'category-sale')
        ->assertJsonCount(1, 'changes')
        ->assertJsonPath('cursor', ms(100));

    $this->getJson('/api/v1/sync/pull?entity=cashflow_entries&since='.ms(300))
        ->assertOk()
        ->assertJsonPath('changes', [])
        ->assertJsonPath('cursor', ms(300));

    Sanctum::actingAs($this->owner);

    $this->getJson('/api/v1/sync/pull?entity=cashflow_entries&since=0')
        ->assertOk()
        ->assertJsonCount(2, 'changes')
        ->assertJsonPath('cursor', ms(400));

    $this->getJson('/api/v1/sync/pull?entity=cashflow_categories&since=0')
        ->assertOk()
        ->assertJsonCount(2, 'changes')
        ->assertJsonPath('cursor', ms(200));
});
