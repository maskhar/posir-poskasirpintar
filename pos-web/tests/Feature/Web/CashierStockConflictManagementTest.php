<?php

use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->store = makeStore('Toko A');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->update(['owner_id' => $this->owner->id]);
});

function stockConflict(int $storeId, array $overrides = []): int
{
    return (int) DB::table('cashier_stock_conflicts')->insertGetId(array_merge([
        'store_id' => $storeId,
        'sale_id' => 'sale-conflict-'.uniqid(),
        'sale_item_id' => 'item-conflict-'.uniqid(),
        'product_id' => null,
        'product_name' => 'Produk terhapus',
        'reason' => 'missing_product',
        'qty' => 2,
        'sale_number' => 'POS-RECON-001',
        'recorded_at' => ms(100),
    ], $overrides));
}

it('lists unresolved and resolved conflicts only for active owners store', function () {
    $ownConflict = stockConflict($this->store->id);
    stockConflict(makeStore('Toko B')->id);

    $this->actingAs($this->owner)
        ->get(route('stock-conflicts.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('StockConflicts/Index')
            ->has('conflicts.data', 1)
            ->where('conflicts.data.0.id', $ownConflict)
            ->where('conflicts.data.0.sale_number', 'POS-RECON-001'));
});

it('requires explicit confirmation and a meaningful note before resolving', function () {
    $conflict = stockConflict($this->store->id);

    $this->actingAs($this->owner)
        ->from(route('stock-conflicts.index'))
        ->post(route('stock-conflicts.resolve', $conflict), [
            'confirm' => false,
            'resolution_note' => 'ok',
        ])
        ->assertRedirect(route('stock-conflicts.index'))
        ->assertSessionHasErrors(['confirm', 'resolution_note']);

    $this->assertDatabaseHas('cashier_stock_conflicts', ['id' => $conflict, 'resolved_at' => null]);
});

it('resolves a current-store conflict with actor and note without changing stock', function () {
    $product = webProduct($this->store, $this->owner, [
        'name' => 'Stok terverifikasi',
        'track_stock' => true,
        'stock' => 9,
    ]);
    $conflict = stockConflict($this->store->id, ['product_id' => $product->id]);

    $this->actingAs($this->owner)
        ->post(route('stock-conflicts.resolve', $conflict), [
            'confirm' => true,
            'resolution_note' => 'Stok fisik diverifikasi; koreksi dilakukan manual.',
        ])
        ->assertRedirect(route('stock-conflicts.index'))
        ->assertSessionHas('success');

    $this->assertDatabaseHas('cashier_stock_conflicts', [
        'id' => $conflict,
        'resolved_by_user_id' => $this->owner->id,
        'resolution_note' => 'Stok fisik diverifikasi; koreksi dilakukan manual.',
    ]);
    $this->assertDatabaseHas('products', ['id' => $product->id, 'stock' => 9]);

    $this->actingAs($this->owner)->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page
            ->where('inventory.stock_conflicts', 0)
            ->where('can_reconcile_stock', true));

    $this->actingAs($this->owner)->post(route('stock-conflicts.resolve', $conflict), [
        'confirm' => true,
        'resolution_note' => 'Tidak boleh menimpa audit awal.',
    ])->assertStatus(409);

    $this->assertDatabaseHas('cashier_stock_conflicts', [
        'id' => $conflict,
        'resolution_note' => 'Stok fisik diverifikasi; koreksi dilakukan manual.',
    ]);
});

it('does not allow resolving another stores conflict', function () {
    $otherConflict = stockConflict(makeStore('Toko B')->id);

    $this->actingAs($this->owner)
        ->post(route('stock-conflicts.resolve', $otherConflict), [
            'confirm' => true,
            'resolution_note' => 'Percobaan lintas tenant.',
        ])
        ->assertNotFound();

    $this->assertDatabaseHas('cashier_stock_conflicts', ['id' => $otherConflict, 'resolved_at' => null]);
});

it('denies cashier and unauthenticated access to stock reconciliation', function () {
    $conflict = stockConflict($this->store->id);
    $cashier = makeMember($this->store, 'cashier');

    $this->actingAs($cashier)->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->where('can_reconcile_stock', false));
    $this->actingAs($cashier)->get(route('stock-conflicts.index'))->assertForbidden();
    $this->actingAs($cashier)->post(route('stock-conflicts.resolve', $conflict), [
        'confirm' => true,
        'resolution_note' => 'Tidak berwenang.',
    ])->assertForbidden();

    auth()->logout();
    $this->get(route('stock-conflicts.index'))->assertRedirect(route('login'));
});
