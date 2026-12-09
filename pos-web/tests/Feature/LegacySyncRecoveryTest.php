<?php

use App\Models\Store;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore('Toko Tujuan');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->forceFill(['owner_id' => $this->owner->id])->save();
    Sanctum::actingAs($this->owner);
});

/** @return array<string,int> */
function legacyCounts(int $products = 1): array
{
    return [
        'categories' => 0,
        'products' => $products,
        'media' => 0,
        'cashier_sessions' => 0,
        'sales' => 0,
        'sale_items' => 0,
        'cashflow_categories' => 0,
        'cashflow_entries' => 0,
    ];
}

/** @return array<string,mixed> */
function legacyPreview(int $storeId, int $ownerId, array $changes, array $overrides = []): array
{
    return array_replace_recursive([
        'store_id' => $storeId,
        'device_id' => 'legacy-device-1',
        'source' => ['user_id' => $ownerId, 'store_id' => null, 'had_previous_sync' => false],
        'attest_target' => false,
        'password' => 'password',
        'manifest' => [
            'snapshot_id' => (string) Str::uuid(),
            'batch_index' => 0,
            'batch_count' => 1,
            'snapshot_entities' => legacyCounts(),
            'batch_entities' => legacyCounts(),
            'payment_evidence_count' => 0,
            'unsupported_count' => 0,
        ],
        'changes' => $changes,
    ], $overrides);
}

it('previews without writing then imports once and ACKs an exact retry', function () {
    $change = envelope('products', 'insert', productPayload(['id' => 'prod-legacy']), 'obx-legacy-product');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$change]);

    $preview = $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', true)
        ->assertJsonPath('counts.total', 1);
    $this->assertDatabaseMissing('products', ['id' => 'prod-legacy']);
    $token = $preview->json('preview_token');

    $commit = [
        'preview_token' => $token,
        'confirmation_store_id' => $this->store->id,
        'device_id' => $payload['device_id'],
        'password' => 'password',
        'changes' => [$change],
    ];
    $this->postJson('/api/v1/sync/legacy/commit', $commit,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('acked.0', 'obx-legacy-product')
        ->assertJsonPath('snapshot_complete', true)
        ->assertJsonPath('summary.imported', 1);
    $this->assertDatabaseHas('products', ['id' => 'prod-legacy', 'store_id' => $this->store->id]);

    $this->postJson('/api/v1/sync/legacy/commit', $commit,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('summary.imported', 0)
        ->assertJsonPath('summary.already_imported', 1)
        ->assertJsonPath('snapshot_complete', true);
    $this->assertDatabaseCount('products', 1);
});

it('requires explicit Owner attestation for unknown origin and rejects password mismatch', function () {
    $change = envelope('products', 'insert', productPayload(['id' => 'prod-unknown']), 'obx-unknown');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$change], [
        'source' => ['user_id' => null, 'store_id' => null, 'had_previous_sync' => true],
    ]);

    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertUnprocessable()
        ->assertJsonValidationErrors('attest_target');

    $payload['attest_target'] = true;
    $payload['password'] = 'wrong';
    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    $payload['password'] = 'password';
    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('provenance', 'owner_attested')
        ->assertJsonPath('can_commit', true);
    $this->assertDatabaseMissing('products', ['id' => 'prod-unknown']);
});

it('does not offer a token for a target ID collision or unportable media', function () {
    $existing = envelope('products', 'insert', productPayload(['id' => 'prod-collision']), 'obx-existing');
    $this->postJson('/api/v1/sync/push', ['changes' => [$existing]])->assertOk();

    $incoming = envelope('products', 'insert', productPayload([
        'id' => 'prod-collision', 'name' => 'Tidak boleh menimpa', 'updated_at' => ms(100),
    ]), 'obx-different');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$incoming]);
    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('preview_token', null)
        ->assertJsonPath('can_commit', false)
        ->assertJsonPath('conflicts.0.id', 'prod-collision');
    $this->assertDatabaseHas('products', ['id' => 'prod-collision', 'name' => 'Kopi Susu']);

    $media = envelope('media', 'insert', [
        'id' => 'media-local-only', 'mime' => 'image/jpeg', 'data' => null,
        'remote_url' => 'file:///device/photo.jpg', 'created_at' => ms(), 'updated_at' => ms(),
    ], 'obx-media');
    $mediaPayload = legacyPreview($this->store->id, $this->owner->id, [$media], [
        'manifest' => ['snapshot_entities' => array_replace(legacyCounts(0), ['media' => 1]),
            'batch_entities' => array_replace(legacyCounts(0), ['media' => 1])],
    ]);
    $this->postJson('/api/v1/sync/legacy/preview', $mediaPayload,
        ['X-Device-Id' => $mediaPayload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', false)
        ->assertJsonPath('blocked.0.reason', 'media_bytes_required');
});

it('skips and ACKs exact same-store rows already synced by a different login without overwriting them', function () {
    $original = envelope('products', 'insert', productPayload([
        'id' => 'prod-cashier-already-synced',
        'stock' => 7,
        'updated_at' => ms(100),
    ]), 'obx-cashier-product');
    $this->postJson('/api/v1/sync/push', ['changes' => [$original]])->assertOk();

    // Server-managed attribution/version fields do not make an otherwise
    // identical business row conflict when the Owner imports this device.
    DB::table('products')->where('id', 'prod-cashier-already-synced')->update([
        'origin_device' => 'cashier-device-1',
        'sync_version' => 4,
    ]);
    $otherActor = makeMember($this->store, 'cashier');
    DB::table('sync_accepted_envelopes')->where('envelope_id', $original['id'])
        ->update(['actor_user_id' => $otherActor->id]);
    $incoming = envelope('products', 'insert', $original['payload'], 'obx-owner-import-copy');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$incoming]);

    $preview = $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', true)
        ->assertJsonPath('counts.already_imported', 1)
        ->assertJsonPath('identical.0.entity', 'products')
        ->assertJsonPath('identical.0.id', 'prod-cashier-already-synced')
        ->assertJsonPath('conflicts', []);

    $before = DB::table('products')->where('id', 'prod-cashier-already-synced')->first();
    $this->postJson('/api/v1/sync/legacy/commit', [
        'preview_token' => $preview->json('preview_token'),
        'confirmation_store_id' => $this->store->id,
        'device_id' => $payload['device_id'],
        'password' => 'password',
        'changes' => [$incoming],
    ], ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('acked.0', 'obx-owner-import-copy')
        ->assertJsonPath('summary.imported', 0)
        ->assertJsonPath('summary.already_imported', 1)
        ->assertJsonPath('snapshot_complete', true);

    $after = DB::table('products')->where('id', 'prod-cashier-already-synced')->first();
    expect($after->stock)->toBe($before->stock)
        ->and($after->sync_version)->toBe($before->sync_version)
        ->and($after->origin_device)->toBe($before->origin_device);
    $this->assertDatabaseCount('products', 1);
});

it('compares JSON text from local SQLite against decoded server JSON for exact sale rows', function () {
    $salePayload = openBillPayload([
        'id' => 'sale-json-recovery',
        'status' => 'completed',
        'payment_method' => 'cash',
        'paid' => 18000,
        'change_due' => 0,
        'payment_allocations' => [['method' => 'cash', 'amount' => 18000]],
        'sold_at' => ms(200),
        'updated_at' => ms(200),
    ]);
    $this->postJson('/api/v1/sync/push', [
        'changes' => [envelope('sales', 'insert', $salePayload, 'obx-cashier-sale-json')],
    ])->assertOk()->assertJsonPath('rejected', []);

    $incoming = envelope('sales', 'insert', array_merge($salePayload, [
        'payment_allocations' => json_encode($salePayload['payment_allocations'], JSON_THROW_ON_ERROR),
    ]), 'obx-owner-sale-json-copy');
    $counts = array_replace(legacyCounts(0), ['sales' => 1]);
    $payload = legacyPreview($this->store->id, $this->owner->id, [$incoming], [
        'manifest' => ['snapshot_entities' => $counts, 'batch_entities' => $counts],
    ]);

    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', true)
        ->assertJsonPath('counts.already_imported', 1)
        ->assertJsonPath('identical.0.entity', 'sales')
        ->assertJsonPath('identical.0.id', 'sale-json-recovery')
        ->assertJsonPath('conflicts', []);
});

it('keeps a same-ID row from another store as a blocking conflict during legacy import', function () {
    $otherStore = makeStore('Toko Lain');
    $product = new \App\Models\Product;
    $product->forceFill(array_merge(array_intersect_key(productPayload(['id' => 'prod-cross-store-collision']),
        array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('products'))), [
        'store_id' => $otherStore->id,
        'sync_version' => 0,
        'origin_device' => 'other-device',
    ]));
    $product->save();

    $incoming = envelope('products', 'insert', productPayload([
        'id' => 'prod-cross-store-collision',
    ]), 'obx-cross-store-copy');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$incoming]);

    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', false)
        ->assertJsonPath('preview_token', null)
        ->assertJsonPath('conflicts.0.entity', 'products')
        ->assertJsonPath('conflicts.0.id', 'prod-cross-store-collision');

    $this->assertDatabaseHas('products', [
        'id' => 'prod-cross-store-collision',
        'store_id' => $otherStore->id,
    ]);
});

it('keeps a divergent same-store row from a different login as a blocking conflict', function () {
    $original = envelope('products', 'insert', productPayload([
        'id' => 'prod-divergent-cashier-row',
        'updated_at' => ms(100),
    ]), 'obx-other-login-product');
    $this->postJson('/api/v1/sync/push', ['changes' => [$original]])->assertOk();
    $otherActor = makeMember($this->store, 'cashier');
    DB::table('sync_accepted_envelopes')->where('envelope_id', $original['id'])
        ->update(['actor_user_id' => $otherActor->id]);

    $incoming = envelope('products', 'insert', array_merge($original['payload'], [
        'name' => 'Nama dari perangkat berbeda',
    ]), 'obx-owner-divergent-copy');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$incoming]);

    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', false)
        ->assertJsonPath('preview_token', null)
        ->assertJsonPath('conflicts.0.entity', 'products')
        ->assertJsonPath('conflicts.0.id', 'prod-divergent-cashier-row');

    $this->assertDatabaseHas('products', [
        'id' => 'prod-divergent-cashier-row',
        'store_id' => $this->store->id,
        'name' => 'Kopi Susu',
    ]);
});

it('never lets a cashier or another Owner migrate data into a shop they do not own', function () {
    $change = envelope('products', 'insert', productPayload(['id' => 'prod-other']), 'obx-other');
    $payload = legacyPreview($this->store->id, $this->owner->id, [$change]);
    $other = makeMember($this->store, 'cashier');
    Sanctum::actingAs($other);
    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertForbidden();

    $differentStore = Store::factory()->create();
    $otherOwner = makeMember($differentStore, 'owner');
    $differentStore->forceFill(['owner_id' => $otherOwner->id])->save();
    Sanctum::actingAs($otherOwner);
    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertForbidden();
    $this->assertDatabaseMissing('products', ['id' => 'prod-other']);
});

it('does not complete snapshot until all declared batches were imported', function () {
    $snapshot = (string) Str::uuid();
    $changeA = envelope('products', 'insert', productPayload(['id' => 'prod-a']), 'obx-a');
    $changeB = envelope('products', 'insert', productPayload(['id' => 'prod-b']), 'obx-b');
    $base = legacyPreview($this->store->id, $this->owner->id, [$changeA], [
        'manifest' => ['snapshot_id' => $snapshot, 'batch_count' => 2,
            'snapshot_entities' => legacyCounts(2)],
    ]);

    $first = $this->postJson('/api/v1/sync/legacy/preview', $base,
        ['X-Device-Id' => $base['device_id']])->assertOk();
    $this->postJson('/api/v1/sync/legacy/commit', [
        'preview_token' => $first->json('preview_token'),
        'confirmation_store_id' => $this->store->id,
        'device_id' => $base['device_id'],
        'password' => 'password',
        'changes' => [$changeA],
    ], ['X-Device-Id' => $base['device_id']])->assertOk()->assertJsonPath('snapshot_complete', false);

    $secondPayload = legacyPreview($this->store->id, $this->owner->id, [$changeB], [
        'manifest' => ['snapshot_id' => $snapshot, 'batch_count' => 2,
            'batch_index' => 1, 'snapshot_entities' => legacyCounts(2)],
    ]);
    $second = $this->postJson('/api/v1/sync/legacy/preview', $secondPayload,
        ['X-Device-Id' => $secondPayload['device_id']])->assertOk();
    $this->postJson('/api/v1/sync/legacy/commit', [
        'preview_token' => $second->json('preview_token'),
        'confirmation_store_id' => $this->store->id,
        'device_id' => $secondPayload['device_id'],
        'password' => 'password',
        'changes' => [$changeB],
    ], ['X-Device-Id' => $secondPayload['device_id']])->assertOk()->assertJsonPath('snapshot_complete', true);
});

it('accepts the exact eight-entity APK manifest after modifier entities are added and imports closed historical sessions', function () {
    expect(array_keys(config('sync.entities')))->toHaveCount(11);
    $sessionId = 'historical-session-legacy';
    $change = envelope('cashier_sessions', 'insert', [
        'id' => $sessionId,
        'opened_at' => ms(10),
        'closed_at' => ms(80),
        'opening_cash' => 25000,
        'expected_cash' => 37000,
        'counted_cash' => 37000,
        'difference' => 0,
        'status' => 'closed',
        'opened_by' => 'Kasir Lama',
        'created_at' => ms(10),
        'updated_at' => ms(80),
    ], 'obx-historical-closed-session');
    $counts = array_replace(legacyCounts(0), ['cashier_sessions' => 1]);
    $payload = legacyPreview($this->store->id, $this->owner->id, [$change], [
        'manifest' => ['snapshot_entities' => $counts, 'batch_entities' => $counts],
    ]);
    $preview = $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', true);
    $this->postJson('/api/v1/sync/legacy/commit', [
        'preview_token' => $preview->json('preview_token'),
        'confirmation_store_id' => $this->store->id,
        'device_id' => $payload['device_id'],
        'password' => 'password',
        'changes' => [$change],
    ], ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('snapshot_complete', true);
    $this->assertDatabaseHas('cashier_sessions', [
        'id' => $sessionId, 'store_id' => $this->store->id, 'status' => 'closed',
    ]);
});

it('imports tombstoned old product and media IDs without deleting or overwriting store data', function () {
    $productId = (string) Str::uuid();
    $mediaId = (string) Str::uuid();
    $product = envelope('products', 'insert', productPayload([
        'id' => $productId,
        'created_at' => ms(10),
        'updated_at' => ms(90),
        'deleted_at' => ms(80),
    ]), 'obx-deleted-old-product');
    $media = envelope('media', 'insert', [
        'id' => $mediaId,
        'mime' => 'image/jpeg',
        'data' => null,
        'remote_url' => null,
        'created_at' => ms(10),
        'updated_at' => ms(90),
        'deleted_at' => ms(80),
    ], 'obx-deleted-old-media');
    $counts = array_replace(legacyCounts(1), ['media' => 1]);
    $payload = legacyPreview($this->store->id, $this->owner->id, [$product, $media], [
        'manifest' => ['snapshot_entities' => $counts, 'batch_entities' => $counts],
    ]);
    $preview = $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', true);
    $this->postJson('/api/v1/sync/legacy/commit', [
        'preview_token' => $preview->json('preview_token'),
        'confirmation_store_id' => $this->store->id,
        'device_id' => $payload['device_id'],
        'password' => 'password',
        'changes' => [$product, $media],
    ], ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('snapshot_complete', true);

    $this->assertDatabaseHas('products', [
        'id' => $productId, 'store_id' => $this->store->id, 'deleted_at' => ms(80),
    ]);
    $this->assertDatabaseHas('media', [
        'id' => $mediaId, 'store_id' => $this->store->id, 'deleted_at' => ms(80), 'remote_url' => null,
    ]);
});

it('accepts complete eleven-entity manifest from newer APKs without forcing old snapshots to declare modifiers', function () {
    $change = envelope('products', 'insert', productPayload(['id' => (string) Str::uuid()]));
    $counts = array_merge(legacyCounts(), [
        'modifier_groups' => 0,
        'modifier_options' => 0,
        'product_modifier_groups' => 0,
    ]);
    $payload = legacyPreview($this->store->id, $this->owner->id, [$change], [
        'manifest' => ['snapshot_entities' => $counts, 'batch_entities' => $counts],
    ]);
    $this->postJson('/api/v1/sync/legacy/preview', $payload,
        ['X-Device-Id' => $payload['device_id']])->assertOk()
        ->assertJsonPath('can_commit', true)
        ->assertJsonPath('counts.by_entity.modifier_groups', 0);
});
