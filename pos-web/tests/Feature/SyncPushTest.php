<?php

use App\Actions\Sale\VoidSale;
use App\Actions\Sync\PushChanges;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Support\StoreContext;
use App\Sync\RejectReason;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore();
    $this->owner = makeMember($this->store, 'owner');
    $this->sampleProduct = webProduct($this->store, $this->owner, [
        'name' => 'Kopi Susu', 'price' => 18000, 'track_stock' => false,
    ]);
    Sanctum::actingAs($this->owner);
});

function syncSaleItemPayload(string $id, string $saleId, string $productId): array
{
    return [
        'id' => $id,
        'sale_id' => $saleId,
        'product_id' => $productId,
        'name_snapshot' => 'Kopi Susu',
        'price_snapshot' => 18000,
        'qty' => 1,
        'discount' => 0,
        'line_total' => 18000,
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ];
}

function syncCashierSessionPayload(string $id): array
{
    return [
        'id' => $id,
        'opened_at' => ms(100),
        'closed_at' => null,
        'opening_cash' => 100000,
        'expected_cash' => 0,
        'counted_cash' => null,
        'difference' => null,
        'status' => 'open',
        'opened_by' => 'Kasir Pagi',
        'note' => null,
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ];
}

function legacyProductStockHint(Product $product, int $stock): array
{
    return [
        'id' => $product->id,
        'category_id' => $product->category_id,
        'name' => $product->name,
        'sku' => $product->sku,
        'barcode' => $product->barcode,
        'barcode_type' => $product->barcode_type,
        'price' => (int) $product->price,
        'cost' => (int) $product->cost,
        'track_stock' => (int) $product->track_stock,
        'stock' => $stock,
        'image_path' => $product->image_path,
        'active' => (int) $product->active,
        'created_at' => (int) $product->created_at,
        'updated_at' => ms(500),
        'deleted_at' => null,
    ];
}

it('applies an insert and scopes it to the active store', function () {
    $res = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload())],
    ])->assertOk();

    expect($res->json('acked'))->toContain('obx-products-prod-1')
        ->and($res->json('rejected'))->toBe([]);

    $this->assertDatabaseHas('products', [
        'id' => 'prod-1',
        'store_id' => $this->store->id,
        'name' => 'Kopi Susu',
        'price' => 18000,
        'sync_version' => 0,
    ]);
});

it('accepts a push when the source outlet matches the active outlet', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [array_merge(envelope('products', 'insert', productPayload(['id' => 'prod-source-match'])), [
            'sourceStoreId' => $this->store->id,
        ])],
    ])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('products', [
        'id' => 'prod-source-match',
        'store_id' => $this->store->id,
    ]);
});

it('rejects an in-flight stale push after the outlet is archived', function (): void {
    $change = envelope('products', 'insert', productPayload(['id' => 'prod-after-outlet-reset']), 'obx-after-outlet-reset');
    $push = app(PushChanges::class);
    StoreContext::set($this->store); // Snapshot set by middleware before lifecycle reset.

    try {
        expect($push->handle([$change])['acked'])->toContain('obx-after-outlet-reset');

        // Simulate the reset committing after middleware passed but before an old
        // request starts applying its next envelope. Reset removes tenant rows and
        // prior acknowledgements while archiving the old ID.
        DB::table('sync_accepted_envelopes')->where('store_id', $this->store->id)->delete();
        DB::table('products')->where('store_id', $this->store->id)->delete();
        DB::table('stores')->where('id', $this->store->id)->update(['archived_at' => now()]);

        $result = $push->handle([$change]);

        expect($result['acked'])->toBeEmpty()
            ->and($result['rejected'])->toBe([
                ['id' => 'obx-after-outlet-reset', 'reason' => RejectReason::ForbiddenEntity->value],
            ]);
        $this->assertDatabaseMissing('products', ['id' => 'prod-after-outlet-reset']);
        $this->assertDatabaseMissing('sync_accepted_envelopes', [
            'store_id' => $this->store->id,
            'envelope_id' => 'obx-after-outlet-reset',
        ]);
    } finally {
        StoreContext::clear();
    }
});

it('rejects untagged legacy queues without applying or acknowledging them', function () {
    $change = envelope('products', 'insert', productPayload(['id' => 'prod-untagged']));
    unset($change['sourceStoreId']);

    $this->postJson('/api/v1/sync/push', ['changes' => [$change]])
        ->assertStatus(426)
        ->assertJsonValidationErrors('changes.0.sourceStoreId')
        ->assertJsonPath('code', 'sync_client_upgrade_required')
        ->assertJsonPath('message', 'Perbarui aplikasi POSIR ke versi 0.3.38 atau lebih baru untuk menyinkronkan secara aman. Antrean lokal tetap tersimpan dan tidak diterima server.');

    $this->assertDatabaseMissing('products', ['id' => 'prod-untagged']);
});

it('rejects a push from a different source outlet before applying any changes', function () {
    $otherStore = Store::factory()->create();

    $this->postJson('/api/v1/sync/push', [
        'changes' => [
            array_merge(envelope('products', 'insert', productPayload(['id' => 'prod-source-mismatch-before'])), [
                'sourceStoreId' => $this->store->id,
            ]),
            array_merge(envelope('products', 'insert', productPayload(['id' => 'prod-source-mismatch'])), [
                'sourceStoreId' => $otherStore->id,
            ]),
        ],
    ], ['X-Store-Id' => (string) $this->store->id])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Antrean transaksi berasal dari outlet lain. Pilih outlet asal untuk menyelesaikan sinkronisasi.');

    $this->assertDatabaseMissing('products', ['id' => 'prod-source-mismatch']);
    $this->assertDatabaseMissing('products', ['id' => 'prod-source-mismatch-before']);
    $this->assertDatabaseMissing('products', ['id' => 'prod-source-mismatch', 'store_id' => $otherStore->id]);
});

it('keeps push tenant isolation when an owner requests a non-member outlet', function () {
    $otherStore = Store::factory()->create();

    $this->postJson('/api/v1/sync/push', [
        'changes' => [array_merge(envelope('products', 'insert', productPayload([
            'id' => 'prod-foreign-store',
            'store_id' => $otherStore->id,
        ])), ['sourceStoreId' => $otherStore->id])],
    ], ['X-Store-Id' => (string) $otherStore->id])->assertForbidden();

    $this->assertDatabaseMissing('products', ['id' => 'prod-foreign-store']);
});

it('rejects a stale update but applies a newer one (LWW)', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload(['updated_at' => ms(100)]))],
    ])->assertOk();

    // Lebih lama → stale
    $stale = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'update', productPayload(['name' => 'Lama', 'updated_at' => ms(50)]), 'obx-stale')],
    ])->assertOk();
    expect($stale->json('rejected'))->toContain(['id' => 'obx-stale', 'reason' => 'stale']);
    $this->assertDatabaseHas('products', ['id' => 'prod-1', 'name' => 'Kopi Susu']);

    // Lebih baru → menang
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'update', productPayload(['name' => 'Baru', 'updated_at' => ms(200)]), 'obx-new')],
    ])->assertOk();
    $this->assertDatabaseHas('products', ['id' => 'prod-1', 'name' => 'Baru', 'sync_version' => 1]);
});

it('turns a delete into a tombstone', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload(['updated_at' => ms(100)]))],
    ])->assertOk();

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'delete', ['id' => 'prod-1', 'deleted_at' => ms(300)], 'obx-del')],
    ])->assertOk()->assertJsonPath('acked.0', 'obx-del');

    $row = Product::withoutGlobalScopes()->find('prod-1');
    expect($row->deleted_at)->toBe(ms(300));
});

it('accepts a minimal delete for a cashflow category not yet received', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_categories', 'delete', [
            'id' => 'category-deleted-before-insert',
            'deleted_at' => ms(300),
        ], 'obx-category-delete')],
    ])->assertOk()->assertJsonPath('acked.0', 'obx-category-delete');

    $this->assertDatabaseHas('cashflow_categories', [
        'id' => 'category-deleted-before-insert',
        'store_id' => $this->store->id,
        'name' => '[deleted]',
        'type' => 'expense',
        'deleted_at' => ms(300),
    ]);

    $this->getJson('/api/v1/sync/pull?entity=cashflow_categories&since=0')
        ->assertOk()
        ->assertJsonPath('changes.0.id', 'category-deleted-before-insert')
        ->assertJsonPath('changes.0.deleted_at', ms(300));
});

it('stores barcode and barcode_type from the client', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload([
            'barcode' => '8991002101234',
            'barcode_type' => 'EAN13',
        ]))],
    ])->assertOk();

    $this->assertDatabaseHas('products', [
        'id' => 'prod-1',
        'barcode' => '8991002101234',
        'barcode_type' => 'EAN13',
    ]);
});

it('falls back to the column default when an old client omits barcode_type', function () {
    // Klien versi lama belum punya kolom barcode_type — payload-nya sengaja
    // dihapus kolomnya, bukan dikirim null (kolomnya NOT NULL).
    $payload = productPayload();
    unset($payload['barcode_type']);

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', $payload)],
    ])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('products', ['id' => 'prod-1', 'barcode_type' => 'EAN13']);
});

it('stores an open bill without creating financial side effects', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', openBillPayload())],
    ])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('sales', [
        'id' => 'sale-open-1',
        'store_id' => $this->store->id,
        'status' => 'open',
        'open_bill_label' => 'Beras',
        'opened_at' => ms(100),
        'origin_device_id' => 'device-origin-1',
        'sold_at' => null,
        'session_id' => null,
    ]);
    $this->assertDatabaseCount('cashflow_entries', 0);
});

it('rejects a cashier manual cashflow envelope in a mixed batch without writing its ledger row', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);

    $result = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', openBillPayload([
                'id' => 'sale-before-rejected-cashflow',
                'number' => 'POS-20260904-008',
                'status' => 'completed',
                'paid' => 18000,
                'origin_device_id' => null,
                'sold_at' => ms(100),
            ]), 'obx-sale-before-rejected-cashflow'),
            envelope('cashflow_entries', 'insert', [
                'id' => 'cashflow-manual-forbidden',
                'direction' => 'debit',
                'amount' => 18000,
                'source' => 'manual',
                'source_ref' => null,
                'note' => 'Manual entry from cashier',
                'occurred_at' => ms(100),
                'created_at' => ms(100),
                'updated_at' => ms(100),
            ], 'obx-cashflow-manual-forbidden'),
        ],
    ], ['X-Device-Id' => 'cashier-device-1'])->assertOk();

    expect($result->json('acked'))->toContain('obx-sale-before-rejected-cashflow')
        ->and($result->json('rejected'))->toContain([
            'id' => 'obx-cashflow-manual-forbidden',
            'reason' => 'forbidden_entity',
        ]);

    $this->assertDatabaseHas('sales', ['id' => 'sale-before-rejected-cashflow']);
    $this->assertDatabaseMissing('cashflow_entries', ['id' => 'cashflow-manual-forbidden']);
});

it('allows only a cashier own completed sale cashflow and safely acks exact replay', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'cashier-device-sale';
    $sale = openBillPayload([
        'id' => 'sale-cashier-cashflow',
        'number' => 'POS-20260904-009',
        'status' => 'completed',
        'paid' => 18000,
        'origin_device_id' => null,
        'sold_at' => ms(100),
    ]);
    $entry = [
        'id' => 'cashflow-sale-generated',
        'category_id' => null,
        'session_id' => null,
        'direction' => 'debit',
        'amount' => 18000,
        'source' => 'sale',
        'source_ref' => 'sale-cashier-cashflow',
        'note' => 'Penjualan POS-20260904-009',
        'occurred_at' => ms(100),
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ];

    $first = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', $sale, 'obx-sale-cashier-cashflow'),
            envelope('sale_items', 'insert', syncSaleItemPayload('item-cashier-cashflow', 'sale-cashier-cashflow', $this->sampleProduct->id), 'obx-item-cashier-cashflow'),
            envelope('cashflow_entries', 'insert', $entry, 'obx-cashflow-sale-generated'),
        ],
    ], ['X-Device-Id' => $device])->assertOk();

    expect($first->json('rejected'))->toBe([])
        ->and($first->json('acked'))->toContain('obx-cashflow-sale-generated');
    $this->assertDatabaseHas('cashflow_entries', [
        'id' => 'cashflow-sale-generated',
        'store_id' => $this->store->id,
        'source' => 'sale',
        'source_ref' => 'sale-cashier-cashflow',
        'direction' => 'debit',
        'amount' => 18000,
    ]);

    $replay = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_entries', 'insert', $entry, 'obx-cashflow-sale-generated')],
    ], ['X-Device-Id' => $device])->assertOk();
    expect($replay->json('acked'))->toBe(['obx-cashflow-sale-generated'])
        ->and($replay->json('rejected'))->toBe([]);
    $this->assertDatabaseCount('cashflow_entries', 1);
});

it('does not let a cashier update or delete a synced sale cashflow entry', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'cashier-device-immutable';
    $entry = [
        'id' => 'cashflow-immutable-sale',
        'category_id' => null,
        'session_id' => null,
        'direction' => 'debit',
        'amount' => 18000,
        'source' => 'sale',
        'source_ref' => 'sale-immutable-cashflow',
        'note' => 'Penjualan POS-20260904-010',
        'occurred_at' => ms(100),
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ];

    $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', openBillPayload([
                'id' => 'sale-immutable-cashflow',
                'number' => 'POS-20260904-010',
                'status' => 'completed',
                'paid' => 18000,
                'origin_device_id' => null,
                'sold_at' => ms(100),
            ]), 'obx-sale-immutable-cashflow'),
            envelope('sale_items', 'insert', syncSaleItemPayload('item-immutable-cashflow', 'sale-immutable-cashflow', $this->sampleProduct->id), 'obx-item-immutable-cashflow'),
            envelope('cashflow_entries', 'insert', $entry, 'obx-cashflow-immutable-sale'),
        ],
    ], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $result = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('cashflow_entries', 'update', array_merge($entry, [
                'amount' => 1,
                'updated_at' => ms(200),
            ]), 'obx-cashflow-immutable-update'),
            envelope('cashflow_entries', 'delete', [
                'id' => 'cashflow-immutable-sale',
                'deleted_at' => ms(300),
            ], 'obx-cashflow-immutable-delete'),
        ],
    ], ['X-Device-Id' => $device])->assertOk();

    expect($result->json('acked'))->toBe([])
        ->and($result->json('rejected'))->toContain(
            ['id' => 'obx-cashflow-immutable-update', 'reason' => 'forbidden_entity'],
            ['id' => 'obx-cashflow-immutable-delete', 'reason' => 'forbidden_entity'],
        );
    $this->assertDatabaseHas('cashflow_entries', [
        'id' => 'cashflow-immutable-sale',
        'amount' => 18000,
        'updated_at' => ms(100),
        'deleted_at' => null,
    ]);
});

it('rejects forged sale revenue and a second ledger row for the same sale', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'cashier-device-forged';
    $base = [
        'id' => 'cashflow-authentic',
        'category_id' => null,
        'session_id' => null,
        'direction' => 'debit',
        'amount' => 18000,
        'source' => 'sale',
        'source_ref' => 'sale-ledger-one',
        'note' => 'Penjualan POS-20260904-011',
        'occurred_at' => ms(100),
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ];

    $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', openBillPayload([
                'id' => 'sale-ledger-one',
                'number' => 'POS-20260904-011',
                'status' => 'completed',
                'paid' => 18000,
                'origin_device_id' => null,
                'sold_at' => ms(100),
            ]), 'obx-sale-ledger-one'),
            envelope('sale_items', 'insert', syncSaleItemPayload('item-ledger-one', 'sale-ledger-one', $this->sampleProduct->id), 'obx-item-ledger-one'),
        ],
    ], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $forged = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('cashflow_entries', 'insert', array_merge($base, [
                'id' => 'cashflow-forged-amount', 'amount' => 99999,
            ]), 'obx-forged-amount'),
            envelope('cashflow_entries', 'insert', array_merge($base, [
                'id' => 'cashflow-forged-note', 'note' => 'Pemasukan palsu',
            ]), 'obx-forged-note'),
        ],
    ], ['X-Device-Id' => $device])->assertOk();

    expect($forged->json('rejected'))->toContain(
        ['id' => 'obx-forged-amount', 'reason' => 'forbidden_entity'],
        ['id' => 'obx-forged-note', 'reason' => 'forbidden_entity'],
    );

    $foreign = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_entries', 'insert', $base, 'obx-foreign-device')],
    ], ['X-Device-Id' => 'another-device'])->assertOk();
    expect($foreign->json('rejected'))->toContain([
        'id' => 'obx-foreign-device', 'reason' => 'forbidden_entity',
    ]);

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_entries', 'insert', $base, 'obx-authentic')],
    ], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('acked.0', 'obx-authentic');

    $duplicate = $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_entries', 'insert', array_merge($base, [
            'id' => 'cashflow-duplicate',
        ]), 'obx-duplicate')],
    ], ['X-Device-Id' => $device])->assertOk();
    expect($duplicate->json('rejected'))->toContain([
        'id' => 'obx-duplicate', 'reason' => 'forbidden_entity',
    ]);
    $this->assertDatabaseCount('cashflow_entries', 1);
});

it('allows an owner to sync a manual cashflow entry', function () {
    $entry = [
        'id' => 'cashflow-owner-manual',
        'category_id' => null,
        'session_id' => null,
        'direction' => 'credit',
        'amount' => 5000,
        'source' => 'manual',
        'source_ref' => null,
        'note' => 'Pengeluaran operasional',
        'occurred_at' => ms(100),
        'created_at' => ms(100),
        'updated_at' => ms(100),
    ];

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashflow_entries', 'insert', $entry, 'obx-cashflow-owner-manual')],
    ])->assertOk()
        ->assertJsonPath('acked.0', 'obx-cashflow-owner-manual')
        ->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('cashflow_entries', [
        'id' => 'cashflow-owner-manual',
        'store_id' => $this->store->id,
        'source' => 'manual',
        'amount' => 5000,
    ]);
});

it('acks only an old APK stock hint after the matching cashier sale movement, without overwriting stock', function () {
    $product = webProduct($this->store, $this->owner, [
        'name' => 'Kopi Stok Lama', 'price' => 18000,
        'track_stock' => true, 'stock' => 5,
    ]);
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'cashier-device-old-apk';
    $hint = legacyProductStockHint($product, 3);
    $hintEnvelope = envelope('products', 'update', $hint, 'obx-old-apk-stock-hint');

    $tooEarly = $this->postJson('/api/v1/sync/push', ['changes' => [$hintEnvelope]], [
        'X-Device-Id' => $device,
    ])->assertOk();
    expect($tooEarly->json('rejected'))->toContain([
        'id' => 'obx-old-apk-stock-hint', 'reason' => 'forbidden_entity',
    ]);

    $sale = openBillPayload([
        'id' => 'sale-old-apk-stock', 'number' => 'POS-20260904-018',
        'subtotal' => 36000, 'total' => 36000, 'paid' => 36000,
        'status' => 'completed', 'sold_at' => ms(200), 'origin_device_id' => null,
    ]);
    $item = array_merge(syncSaleItemPayload('item-old-apk-stock', $sale['id'], $product->id), [
        'product_id' => $product->id, 'qty' => 2, 'line_total' => 36000,
    ]);
    $receipt = [
        'id' => 'ledger-old-apk-stock', 'category_id' => null,
        'session_id' => null, 'direction' => 'debit', 'amount' => 36000,
        'source' => 'sale', 'source_ref' => $sale['id'],
        'note' => 'Penjualan POS-20260904-018',
        'occurred_at' => ms(200), 'created_at' => ms(201), 'updated_at' => ms(201),
    ];

    // Legacy outbox places product update before revenue. Server must reorder.
    $result = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', $sale, 'obx-old-apk-sale'),
        envelope('sale_items', 'insert', $item, 'obx-old-apk-item'),
        $hintEnvelope,
        envelope('cashflow_entries', 'insert', $receipt, 'obx-old-apk-ledger'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($result->json('rejected'))->toBe([])
        ->and($result->json('acked'))->toHaveCount(4);
    $this->assertDatabaseHas('products', [
        'id' => $product->id, 'stock' => 3, 'name' => 'Kopi Stok Lama',
    ]);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 1);

    $this->postJson('/api/v1/sync/push', ['changes' => [$hintEnvelope]], [
        'X-Device-Id' => $device,
    ])->assertOk()->assertJsonPath('acked.0', 'obx-old-apk-stock-hint');
    $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 3]);

    $forgery = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('products', 'update', array_merge($hint, ['name' => 'Harga dan nama palsu']), 'obx-forged-product'),
        envelope('products', 'delete', ['id' => $product->id, 'deleted_at' => ms(700)], 'obx-delete-product'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($forgery->json('rejected'))->toContain(
        ['id' => 'obx-forged-product', 'reason' => 'forbidden_entity'],
        ['id' => 'obx-delete-product', 'reason' => 'forbidden_entity'],
    );
    $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 3, 'name' => 'Kopi Stok Lama']);
});

it('lets a cashier hold, rehold, complete and discard only their own open bills', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'device-pos-lifecycle';
    $sale = openBillPayload([
        'id' => 'sale-held-lifecycle',
        'number' => 'POS-20260904-013',
        'origin_device_id' => $device,
    ]);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', $sale, 'obx-held-sale'),
        envelope('sale_items', 'insert', syncSaleItemPayload('item-original', 'sale-held-lifecycle', $this->sampleProduct->id), 'obx-held-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'update', array_merge($sale, [
            'open_bill_label' => 'Meja 2', 'updated_at' => ms(200),
        ]), 'obx-rehold-sale'),
        envelope('sale_items', 'delete', [
            'id' => 'item-original', 'deleted_at' => ms(300),
        ], 'obx-rehold-old-item'),
        envelope('sale_items', 'insert', array_merge(
            syncSaleItemPayload('item-rehold', 'sale-held-lifecycle', $this->sampleProduct->id),
            ['created_at' => ms(300), 'updated_at' => ms(300)],
        ), 'obx-rehold-new-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $completed = array_merge($sale, [
        'open_bill_label' => 'Meja 2',
        'status' => 'completed',
        'paid' => 18000,
        'sold_at' => ms(400),
        'updated_at' => ms(400),
    ]);
    $receipt = [
        'id' => 'ledger-held-lifecycle',
        'category_id' => 'device-local-category',
        'session_id' => null,
        'direction' => 'debit',
        'amount' => 18000,
        'source' => 'sale',
        'source_ref' => 'sale-held-lifecycle',
        'note' => 'Penjualan POS-20260904-013',
        'occurred_at' => ms(400),
        'created_at' => ms(500),
        'updated_at' => ms(500),
    ];
    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashflow_entries', 'insert', $receipt, 'obx-complete-receipt'),
        envelope('sale_items', 'insert', array_merge(
            syncSaleItemPayload('item-completed', 'sale-held-lifecycle', $this->sampleProduct->id),
            ['created_at' => ms(500), 'updated_at' => ms(500)],
        ), 'obx-complete-item'),
        envelope('sales', 'update', $completed, 'obx-complete-sale'),
        envelope('sale_items', 'delete', [
            'id' => 'item-rehold', 'deleted_at' => ms(450),
        ], 'obx-complete-old-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('sales', ['id' => 'sale-held-lifecycle', 'status' => 'completed']);
    $this->assertDatabaseHas('cashflow_entries', ['id' => 'ledger-held-lifecycle', 'amount' => 18000]);
    $this->assertDatabaseHas('sale_items', ['id' => 'item-completed', 'deleted_at' => null]);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', openBillPayload([
            'id' => 'sale-discard-lifecycle',
            'number' => 'POS-20260904-014',
            'origin_device_id' => $device,
        ]), 'obx-discard-open'),
        envelope('sale_items', 'insert', syncSaleItemPayload('item-discard', 'sale-discard-lifecycle', $this->sampleProduct->id), 'obx-discard-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'delete', ['id' => 'sale-discard-lifecycle', 'deleted_at' => ms(600)], 'obx-discard-sale'),
        envelope('sale_items', 'delete', ['id' => 'item-discard', 'deleted_at' => ms(600)], 'obx-discard-item-delete'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    $this->assertDatabaseHas('sales', ['id' => 'sale-discard-lifecycle', 'deleted_at' => ms(600)]);
    $this->assertDatabaseHas('sale_items', ['id' => 'item-discard', 'deleted_at' => ms(600)]);
});

it('syncs an offline hold completed before first connection in dependency order', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'device-offline-hold-complete';
    $saleId = 'sale-offline-held-completed';
    $sale = openBillPayload([
        'id' => $saleId,
        'number' => 'POS-20260904-017',
        'origin_device_id' => $device,
    ]);
    $completed = array_merge($sale, [
        'status' => 'completed',
        'paid' => 18000,
        'sold_at' => ms(300),
        'updated_at' => ms(300),
    ]);
    $oldItem = syncSaleItemPayload('item-offline-original', $saleId, $this->sampleProduct->id);
    $newItem = array_merge(
        syncSaleItemPayload('item-offline-final', $saleId, $this->sampleProduct->id),
        ['created_at' => ms(250), 'updated_at' => ms(250)],
    );
    $receipt = [
        'id' => 'ledger-offline-final',
        'category_id' => 'local-system-sales-category',
        'session_id' => null,
        'direction' => 'debit',
        'amount' => 18000,
        'source' => 'sale',
        'source_ref' => $saleId,
        'note' => 'Penjualan POS-20260904-017',
        'occurred_at' => ms(300),
        'created_at' => ms(301),
        'updated_at' => ms(301),
    ];

    // Client outbox can report operation sequence even when server batching
    // ties timestamps: hold, item, complete, replace item, then ledger.
    $offlineChanges = [
        envelope('sales', 'insert', $sale, 'obx-offline-sale-insert'),
        envelope('sale_items', 'insert', $oldItem, 'obx-offline-old-item-insert'),
        envelope('sales', 'update', $completed, 'obx-offline-sale-complete'),
        envelope('sale_items', 'delete', ['id' => 'item-offline-original', 'deleted_at' => ms(250)], 'obx-offline-old-item-delete'),
        envelope('sale_items', 'insert', $newItem, 'obx-offline-final-item-insert'),
        envelope('cashflow_entries', 'insert', $receipt, 'obx-offline-ledger'),
    ];
    $result = $this->postJson('/api/v1/sync/push', ['changes' => $offlineChanges], ['X-Device-Id' => $device])->assertOk();

    expect($result->json('rejected'))->toBe([])
        ->and($result->json('acked'))->toHaveCount(6);
    $this->assertDatabaseHas('sales', ['id' => $saleId, 'status' => 'completed']);
    $this->assertDatabaseHas('sale_items', ['id' => 'item-offline-original', 'deleted_at' => ms(250)]);
    $this->assertDatabaseHas('sale_items', ['id' => 'item-offline-final', 'deleted_at' => null]);
    $this->assertDatabaseHas('cashflow_entries', ['id' => 'ledger-offline-final', 'amount' => 18000]);

    $retry = $this->postJson('/api/v1/sync/push', ['changes' => $offlineChanges], ['X-Device-Id' => $device])->assertOk();
    expect($retry->json('rejected'))->toBe([])
        ->and($retry->json('acked'))->toHaveCount(6);
    $this->assertDatabaseCount('cashflow_entries', 1);
});

it('denies a cashier changes to another cashiers sale, items and session even on the same device', function () {
    $first = makeMember($this->store, 'cashier');
    Sanctum::actingAs($first);
    $device = 'shared-device-not-authority';
    $sale = openBillPayload([
        'id' => 'sale-first-cashier',
        'number' => 'POS-20260904-015',
        'origin_device_id' => $device,
    ]);
    $session = syncCashierSessionPayload('session-first-cashier');

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $session, 'obx-first-session'),
        envelope('sales', 'insert', $sale, 'obx-first-sale'),
        envelope('sale_items', 'insert', syncSaleItemPayload('item-first-cashier', 'sale-first-cashier', $this->sampleProduct->id), 'obx-first-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $second = makeMember($this->store, 'cashier');
    Sanctum::actingAs($second);
    $result = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'update', array_merge($sale, [
            'status' => 'completed', 'sold_at' => ms(200), 'updated_at' => ms(200),
        ]), 'obx-steal-sale'),
        envelope('sale_items', 'delete', ['id' => 'item-first-cashier', 'deleted_at' => ms(200)], 'obx-steal-item'),
        envelope('cashier_sessions', 'update', array_merge($session, [
            'status' => 'closed', 'closed_at' => ms(200), 'updated_at' => ms(200),
        ]), 'obx-steal-session'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($result->json('acked'))->toBe([])
        ->and($result->json('rejected'))->toHaveCount(3);
    $this->assertDatabaseHas('sales', ['id' => 'sale-first-cashier', 'status' => 'open']);
    $this->assertDatabaseHas('sale_items', ['id' => 'item-first-cashier', 'deleted_at' => null]);
    $this->assertDatabaseHas('cashier_sessions', ['id' => 'session-first-cashier', 'status' => 'open']);
});

it('validates opening cash and preserves legacy Owner session rows with null cashier name', function () {
    StoreContext::clear();
    $session = syncCashierSessionPayload('session-zero-float-owner');
    $session['opening_cash'] = 0;
    $session['opened_by'] = null;
    $device = 'device-zero-float-owner';

    $missingAmount = $session;
    unset($missingAmount['opening_cash']);
    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $missingAmount, 'obx-opening-cash-missing'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected.0.reason', 'invalid_payload');

    $negativeAmount = array_merge($session, ['opening_cash' => -1, 'opened_by' => 'Kasir Sore']);
    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $negativeAmount, 'obx-opening-cash-negative'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected.0.reason', 'invalid_payload');

    $missingName = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $session, 'obx-zero-float-missing-cashier'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($missingName->json('rejected'))->toBe([]);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $session['id'], 'opening_cash' => 0, 'opened_by' => null,
    ]);

    $emptyNameSession = array_merge($session, [
        'id' => 'session-invalid-owner-cashier', 'opened_by' => str_repeat('x', 161),
        'updated_at' => ms(200), 'created_at' => ms(200),
    ]);
    $emptyName = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $emptyNameSession, 'obx-zero-float-invalid-cashier'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($emptyName->json('rejected'))->toBe([[
        'id' => 'obx-zero-float-invalid-cashier', 'reason' => 'invalid_payload',
    ]]);

    $session['opened_by'] = 'Kasir Sore';
    $session['id'] = 'session-zero-float-owner-with-name';
    $session['updated_at'] = ms(300);
    $synced = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $session, 'obx-zero-float-valid'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($synced->json('rejected'))->toBe([]);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $session['id'], 'opening_cash' => 0, 'opened_by' => 'Kasir Sore',
    ]);
});

it('ignores a forged opened_by value from Kasir and stores their authenticated account name', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $session = syncCashierSessionPayload('session-forged-cashier-name');
    $session['opening_cash'] = 0;
    $session['opened_by'] = 'Nama Kasir Palsu';

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashier_sessions', 'insert', $session, 'obx-forged-cashier-name')],
    ], ['X-Device-Id' => 'device-forged-cashier-name'])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $session['id'], 'opening_cash' => 0, 'opened_by' => $cashier->name,
    ]);
    $this->assertDatabaseMissing('cashier_sessions', [
        'id' => $session['id'], 'opened_by' => 'Nama Kasir Palsu',
    ]);
});

it('accepts the account name as the assigned cashier when Owner is also on duty', function () {
    $session = syncCashierSessionPayload('session-owner-on-duty');
    $session['opened_by'] = $this->owner->name;

    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('cashier_sessions', 'insert', $session, 'obx-owner-on-duty')],
    ], ['X-Device-Id' => 'device-owner-on-duty'])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $session['id'], 'opened_by' => $this->owner->name,
    ]);
});

it('prevents cashier void and deletion after sale completion', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'cashier-no-void';
    $sale = openBillPayload([
        'id' => 'sale-cashier-finished',
        'number' => 'POS-20260904-016',
        'status' => 'completed',
        'paid' => 18000,
        'sold_at' => ms(100),
        'origin_device_id' => null,
    ]);
    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', $sale, 'obx-finished-sale'),
        envelope('sale_items', 'insert', syncSaleItemPayload('item-cashier-finished', 'sale-cashier-finished', $this->sampleProduct->id), 'obx-finished-item'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $attempts = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'update', array_merge($sale, ['status' => 'void', 'updated_at' => ms(200)]), 'obx-cashier-void'),
        envelope('sales', 'delete', ['id' => 'sale-cashier-finished', 'deleted_at' => ms(300)], 'obx-cashier-delete'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($attempts->json('acked'))->toBe([])
        ->and($attempts->json('rejected'))->toHaveCount(2);
    $this->assertDatabaseHas('sales', ['id' => 'sale-cashier-finished', 'status' => 'completed', 'deleted_at' => null]);
});

it('lets a cashier open and close only their own session', function () {
    $cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($cashier);
    $device = 'device-session-owner';
    $session = syncCashierSessionPayload('session-own-cashier');

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'insert', $session, 'obx-open-own-session'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $session['id'], 'opened_by' => $cashier->name,
    ]);

    $cashSale = openBillPayload([
        'id' => 'sale-session-cash', 'session_id' => $session['id'],
        'number' => 'POS-SESSION-CASH', 'subtotal' => 18000, 'total' => 18000,
        'paid' => 18000, 'status' => 'completed', 'sold_at' => ms(150),
        'origin_device_id' => null,
    ]);
    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('sales', 'insert', $cashSale, 'obx-session-cash-sale'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    expect($cashier->can('catalog.manage'))->toBeFalse();
    $this->assertDatabaseHas('sales', ['id' => 'sale-session-cash', 'session_id' => $session['id'], 'total' => 18000]);

    $forgedClose = array_merge($session, [
        'status' => 'closed', 'closed_at' => ms(200),
        'counted_cash' => 120000, 'expected_cash' => 999999,
        'difference' => -879999, 'updated_at' => ms(200),
    ]);
    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'update', $forgedClose, 'obx-forged-close-session'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', [[
        'id' => 'obx-forged-close-session', 'reason' => 'forbidden_entity',
    ]]);

    $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'update', array_merge($session, [
            'status' => 'closed', 'closed_at' => ms(200),
            'counted_cash' => 120000, 'expected_cash' => 118000,
            'difference' => 2000, 'updated_at' => ms(200),
        ]), 'obx-close-own-session'),
    ]], ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $this->assertDatabaseHas('cashier_sessions', [
        'id' => 'session-own-cashier', 'status' => 'closed',
        'expected_cash' => 118000, 'counted_cash' => 120000, 'difference' => 2000,
    ]);

    $delete = $this->postJson('/api/v1/sync/push', ['changes' => [
        envelope('cashier_sessions', 'delete', ['id' => 'session-own-cashier', 'deleted_at' => ms(300)], 'obx-delete-session'),
    ]], ['X-Device-Id' => $device])->assertOk();
    expect($delete->json('rejected'))->toContain(['id' => 'obx-delete-session', 'reason' => 'forbidden_entity']);
});

it('rejects voiding an open bill without financial side effects', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', openBillPayload())],
    ])->assertOk();

    $sale = Sale::query()->findOrFail('sale-open-1');

    expect(fn () => app(VoidSale::class)->handle($sale))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseHas('sales', ['id' => 'sale-open-1', 'status' => 'open']);
    $this->assertDatabaseCount('cashflow_entries', 0);
});

it('rejects foreign open bill mutations and allows the origin device', function () {
    $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'insert', openBillPayload([
                'id' => 'sale-open-rehold',
                'number' => 'POS-20260904-002',
            ]), 'obx-open-rehold'),
            envelope('sales', 'insert', openBillPayload([
                'id' => 'sale-open-complete',
                'number' => 'POS-20260904-003',
            ]), 'obx-open-complete'),
            envelope('sales', 'insert', openBillPayload([
                'id' => 'sale-open-delete',
                'number' => 'POS-20260904-004',
            ]), 'obx-open-delete'),
        ],
    ], ['X-Device-Id' => 'device-origin-1'])->assertOk();

    $foreign = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'update', openBillPayload([
                'id' => 'sale-open-rehold',
                'number' => 'POS-20260904-002',
                'open_bill_label' => 'Diubah perangkat asing',
                'origin_device_id' => 'device-foreign-1',
                'updated_at' => ms(200),
            ]), 'obx-foreign-rehold'),
            envelope('sales', 'update', openBillPayload([
                'id' => 'sale-open-complete',
                'number' => 'POS-20260904-003',
                'status' => 'completed',
                'paid' => 18000,
                'sold_at' => ms(200),
                'origin_device_id' => 'device-foreign-1',
                'updated_at' => ms(200),
            ]), 'obx-foreign-complete'),
            envelope('sales', 'delete', [
                'id' => 'sale-open-delete',
                'deleted_at' => ms(200),
            ], 'obx-foreign-delete'),
        ],
    ], ['X-Device-Id' => 'device-foreign-1'])->assertOk();

    expect($foreign->json('acked'))->toBe([])
        ->and($foreign->json('rejected'))->toContain(
            ['id' => 'obx-foreign-rehold', 'reason' => 'forbidden'],
            ['id' => 'obx-foreign-complete', 'reason' => 'forbidden'],
            ['id' => 'obx-foreign-delete', 'reason' => 'forbidden'],
        );

    foreach (['sale-open-rehold', 'sale-open-complete', 'sale-open-delete'] as $id) {
        $this->assertDatabaseHas('sales', [
            'id' => $id,
            'status' => 'open',
            'open_bill_label' => 'Beras',
            'origin_device_id' => 'device-origin-1',
            'updated_at' => ms(100),
            'deleted_at' => null,
        ]);
    }

    $origin = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('sales', 'update', openBillPayload([
                'id' => 'sale-open-rehold',
                'number' => 'POS-20260904-002',
                'open_bill_label' => 'Diubah perangkat asal',
                'origin_device_id' => 'device-foreign-1',
                'updated_at' => ms(300),
            ]), 'obx-origin-rehold'),
            envelope('sales', 'update', openBillPayload([
                'id' => 'sale-open-complete',
                'number' => 'POS-20260904-003',
                'status' => 'completed',
                'paid' => 18000,
                'sold_at' => ms(300),
                'origin_device_id' => 'device-foreign-1',
                'updated_at' => ms(300),
            ]), 'obx-origin-complete'),
            envelope('sales', 'delete', [
                'id' => 'sale-open-delete',
                'deleted_at' => ms(300),
            ], 'obx-origin-delete'),
        ],
    ], ['X-Device-Id' => 'device-origin-1'])->assertOk();

    expect($origin->json('rejected'))->toBe([])
        ->and($origin->json('acked'))->toContain(
            'obx-origin-rehold',
            'obx-origin-complete',
            'obx-origin-delete',
        );

    $this->assertDatabaseHas('sales', [
        'id' => 'sale-open-rehold',
        'status' => 'open',
        'open_bill_label' => 'Diubah perangkat asal',
        'origin_device_id' => 'device-origin-1',
        'updated_at' => ms(300),
        'deleted_at' => null,
    ]);
    $this->assertDatabaseHas('sales', [
        'id' => 'sale-open-complete',
        'status' => 'completed',
        'paid' => 18000,
        'sold_at' => ms(300),
        'origin_device_id' => 'device-origin-1',
        'updated_at' => ms(300),
        'deleted_at' => null,
    ]);
    $this->assertDatabaseHas('sales', [
        'id' => 'sale-open-delete',
        'status' => 'open',
        'origin_device_id' => 'device-origin-1',
        'updated_at' => ms(300),
        'deleted_at' => ms(300),
    ]);
});

it('rejects unknown and forbidden entities', function () {
    $res = $this->postJson('/api/v1/sync/push', [
        'changes' => [
            envelope('widgets', 'insert', ['id' => 'w1', 'updated_at' => ms()], 'obx-unknown'),
            envelope('settings', 'insert', ['id' => 's1', 'updated_at' => ms()], 'obx-forbidden'),
        ],
    ])->assertOk();

    expect($res->json('rejected'))
        ->toContain(['id' => 'obx-unknown', 'reason' => 'unknown_entity'])
        ->toContain(['id' => 'obx-forbidden', 'reason' => 'forbidden_entity']);
});

it('isolates tenants: store B cannot see store A data', function () {
    // store A (aktif) menerima produk
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('products', 'insert', productPayload())],
    ])->assertOk();

    // store B lain
    $storeB = Store::factory()->create();
    $ownerB = makeMember($storeB, 'owner');
    Sanctum::actingAs($ownerB);

    $this->getJson('/api/v1/sync/pull?entity=products&since=0')
        ->assertOk()
        ->assertJsonPath('changes', []);
});
