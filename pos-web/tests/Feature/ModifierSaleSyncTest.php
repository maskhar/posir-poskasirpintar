<?php

use App\Actions\Sync\WriteEntity;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->store = makeStore();
    \App\Support\StoreContext::set($this->store);
    $this->owner = makeMember($this->store, 'owner');
    $this->product = webProduct($this->store, $this->owner, ['price' => 18000]);
    \App\Support\StoreContext::set($this->store);
    $writer = app(WriteEntity::class);
    $this->groupId = $writer->upsert('modifier_groups', ['name' => 'Level', 'active' => 1]);
    $this->optionId = $writer->upsert('modifier_options', [
        'group_id' => $this->groupId, 'name' => 'Pedas', 'price_delta' => 2000, 'active' => 1,
    ]);
    $writer->upsert('product_modifier_groups', [
        'product_id' => $this->product->id, 'modifier_group_id' => $this->groupId,
        'required' => 0, 'min_select' => 0, 'max_select' => 1,
    ]);
    $this->cashier = makeMember($this->store, 'cashier');
    Sanctum::actingAs($this->cashier);
});

function modifierSaleBatch(string $suffix, array $override = []): array
{
    $item = array_merge([
        'id' => "item-$suffix", 'sale_id' => "sale-$suffix", 'product_id' => test()->product->id,
        'name_snapshot' => 'Kopi Susu', 'price_snapshot' => 18000, 'qty' => 1,
        'discount' => 0, 'modifier_total_snapshot' => 2000,
        'modifiers_snapshot' => [[
            'group_id' => test()->groupId, 'group_name' => 'Level',
            'option_id' => test()->optionId, 'option_name' => 'Pedas', 'price_delta' => 2000,
        ]],
        'line_total' => 20000, 'created_at' => ms(100), 'updated_at' => ms(100),
    ], $override);

    $sale = openBillPayload([
        'id' => "sale-$suffix", 'number' => "POS-$suffix", 'subtotal' => 20000,
        'total' => 20000, 'paid' => 20000, 'status' => 'completed',
        'origin_device_id' => null, 'sold_at' => ms(100),
    ]);

    return [
        envelope('sales', 'insert', $sale, "obx-sale-$suffix"),
        envelope('sale_items', 'insert', $item, "obx-item-$suffix"),
        envelope('cashflow_entries', 'insert', [
            'id' => "cashflow-$suffix", 'session_id' => null, 'direction' => 'debit',
            'amount' => 20000, 'source' => 'sale', 'source_ref' => "sale-$suffix",
            'note' => "Penjualan POS-$suffix", 'occurred_at' => ms(100),
            'created_at' => ms(100), 'updated_at' => ms(100),
        ], "obx-ledger-$suffix"),
    ];
}

it('accepts priced catalog modifiers and recalculates sale total on server', function () {
    $result = $this->postJson('/api/v1/sync/push', ['changes' => modifierSaleBatch('valid')],
        ['X-Device-Id' => 'modifier-device'])->assertOk();

    expect($result->json('rejected'))->toBe([]);
    $this->assertDatabaseHas('cashflow_entries', ['id' => 'cashflow-valid', 'amount' => 20000]);
});

it('accepts an unmodified offline sale at its historical base price after catalog price changes', function () {
    $this->product->forceFill(['price' => 23000, 'track_stock' => true, 'stock' => 5])->save();
    $batch = modifierSaleBatch('legacy-offline', [
        'modifiers_snapshot' => [],
        'modifier_total_snapshot' => 0,
        'price_snapshot' => 18000,
        'line_total' => 18000,
    ]);
    $batch[0]['payload'] = array_merge($batch[0]['payload'], [
        'subtotal' => 18000, 'total' => 18000, 'paid' => 18000,
    ]);
    $batch[2]['payload']['amount'] = 18000;

    $result = $this->postJson('/api/v1/sync/push', ['changes' => $batch],
        ['X-Device-Id' => 'modifier-device'])->assertOk();

    expect($result->json('rejected'))->toBe([]);
    $this->assertDatabaseHas('cashflow_entries', ['id' => 'cashflow-legacy-offline', 'amount' => 18000]);
    expect((int) $this->product->fresh()->stock)->toBe(4);
    $this->assertDatabaseHas('cashier_sale_stock_movements', [
        'sale_id' => 'sale-legacy-offline', 'product_id' => $this->product->id, 'qty' => 1,
    ]);
});

it('normalizes legacy double-encoded modifier snapshots before applying cashier stock exactly once', function () {
    $this->product->forceFill(['track_stock' => true, 'stock' => 5])->save();
    $device = 'modifier-legacy-device';
    $batch = modifierSaleBatch('legacy-json-string');

    $this->postJson('/api/v1/sync/push', ['changes' => array_slice($batch, 0, 2)],
        ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $snapshot = $batch[1]['payload']['modifiers_snapshot'];
    DB::table('sale_items')->where('id', 'item-legacy-json-string')->update([
        'modifiers_snapshot' => json_encode(json_encode($snapshot, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR),
    ]);
    $beforeLedgerSnapshot = DB::table('sale_items')->where('id', 'item-legacy-json-string')->value('modifiers_snapshot');
    expect(json_decode($beforeLedgerSnapshot, true, 512, JSON_THROW_ON_ERROR))->toBeString();

    $ledger = [$batch[2]];
    $this->postJson('/api/v1/sync/push', ['changes' => $ledger],
        ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);

    $storedSnapshot = DB::table('sale_items')->where('id', 'item-legacy-json-string')->value('modifiers_snapshot');
    expect(json_decode($storedSnapshot, true, 512, JSON_THROW_ON_ERROR))->toBe($snapshot)
        ->and((int) $this->product->fresh()->stock)->toBe(4);
    $this->assertDatabaseHas('cashflow_entries', ['id' => 'cashflow-legacy-json-string', 'amount' => 20000]);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 1);

    // Exact envelope retry is ACK-only and cannot apply stock twice.
    $this->postJson('/api/v1/sync/push', ['changes' => $ledger],
        ['X-Device-Id' => $device])->assertOk()->assertJsonPath('rejected', []);
    expect((int) $this->product->fresh()->stock)->toBe(4);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 1);
});

it('normalizes incoming JSON-text modifier snapshots and rejects malformed or non-list snapshots', function () {
    $this->product->forceFill(['track_stock' => true, 'stock' => 5])->save();
    $batch = modifierSaleBatch('json-text');
    $snapshot = $batch[1]['payload']['modifiers_snapshot'];
    $batch[1]['payload']['modifiers_snapshot'] = json_encode($snapshot, JSON_THROW_ON_ERROR);

    $this->postJson('/api/v1/sync/push', ['changes' => $batch],
        ['X-Device-Id' => 'modifier-json-text-device'])->assertOk()->assertJsonPath('rejected', []);

    $stored = DB::table('sale_items')->where('id', 'item-json-text')->value('modifiers_snapshot');
    expect(json_decode($stored, true, 512, JSON_THROW_ON_ERROR))->toBe($snapshot)
        ->and((int) $this->product->fresh()->stock)->toBe(4);

    $malformed = modifierSaleBatch('json-object', [
        'modifiers_snapshot' => json_encode(['not' => 'a list'], JSON_THROW_ON_ERROR),
    ]);
    $result = $this->postJson('/api/v1/sync/push', ['changes' => $malformed],
        ['X-Device-Id' => 'modifier-json-object-device'])->assertOk();

    expect($result->json('rejected'))->toContain(['id' => 'obx-item-json-object', 'reason' => 'invalid_payload'])
        ->and($result->json('rejected'))->toContain(['id' => 'obx-ledger-json-object', 'reason' => 'invalid_payload'])
        ->and((int) $this->product->fresh()->stock)->toBe(4);
    $this->assertDatabaseMissing('cashflow_entries', ['id' => 'cashflow-json-object']);

    $malformed = modifierSaleBatch('json-malformed', ['modifiers_snapshot' => '[not-json']);
    $result = $this->postJson('/api/v1/sync/push', ['changes' => $malformed],
        ['X-Device-Id' => 'modifier-json-malformed-device'])->assertOk();

    expect($result->json('rejected'))->toContain(['id' => 'obx-item-json-malformed', 'reason' => 'invalid_payload'])
        ->and($result->json('rejected'))->toContain(['id' => 'obx-ledger-json-malformed', 'reason' => 'invalid_payload'])
        ->and((int) $this->product->fresh()->stock)->toBe(4);
    $this->assertDatabaseMissing('cashflow_entries', ['id' => 'cashflow-json-malformed']);
    $this->assertDatabaseCount('cashier_sale_stock_movements', 1);
});

it('rejects forged option surcharge without crediting sale', function () {
    $batch = modifierSaleBatch('forged', [
        'modifiers_snapshot' => [[
            'group_id' => $this->groupId, 'group_name' => 'Level',
            'option_id' => $this->optionId, 'option_name' => 'Pedas', 'price_delta' => 9000,
        ]],
    ]);
    $result = $this->postJson('/api/v1/sync/push', ['changes' => $batch],
        ['X-Device-Id' => 'modifier-device'])->assertOk();

    expect($result->json('rejected'))->toContain(['id' => 'obx-ledger-forged', 'reason' => 'invalid_payload']);
    $this->assertDatabaseMissing('cashflow_entries', ['id' => 'cashflow-forged']);
});

it('refuses cashier mutation of catalog option entity', function () {
    $result = $this->postJson('/api/v1/sync/push', ['changes' => [envelope('modifier_options', 'insert', [
        'id' => 'forged-option', 'group_id' => $this->groupId, 'name' => 'Forged',
        'price_delta' => 999999, 'created_at' => ms(100), 'updated_at' => ms(100),
    ], 'obx-forged-option')]], ['X-Device-Id' => 'modifier-device'])->assertOk();

    expect($result->json('rejected'))->toContain(['id' => 'obx-forged-option', 'reason' => 'forbidden_entity']);
});
