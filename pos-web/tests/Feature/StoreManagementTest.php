<?php

use App\Models\Store;
use Laravel\Sanctum\Sanctum;

it('blocks owner self-service outlet creation until a branch subscription exists', function () {
    $store = makeStore();
    $owner = makeMember($store, 'owner');
    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/stores', ['name' => 'Cabang Bandung'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Paket gratis mencakup 1 outlet. Outlet tambahan memerlukan langganan aktif. Outlet dan data yang sudah ada tetap dapat digunakan.');

    $this->assertDatabaseMissing('stores', ['name' => 'Cabang Bandung', 'owner_id' => $owner->id]);
    expect($owner->fresh()->stores()->count())->toBe(1);
});

it('forbids cashiers from creating an outlet', function () {
    $store = makeStore();
    Sanctum::actingAs(makeMember($store, 'cashier'));
    $this->postJson('/api/v1/stores', ['name' => 'Tidak boleh'])->assertForbidden();
    $this->assertDatabaseMissing('stores', ['name' => 'Tidak boleh']);
});

it('lets an owner rename their outlet', function () {
    $store = makeStore('Lama');
    $owner = makeMember($store, 'owner');
    Sanctum::actingAs($owner);

    $this->patchJson("/api/v1/stores/{$store->id}", ['name' => 'Baru'])
        ->assertOk()
        ->assertJsonPath('store.name', 'Baru');

    expect($store->fresh()->name)->toBe('Baru');
});

it('lets an owner update contact details while preserving them on legacy name-only updates', function () {
    $store = makeStore('Toko Lama');
    $owner = makeMember($store, 'owner');
    Sanctum::actingAs($owner);

    $this->patchJson("/api/v1/stores/{$store->id}", [
        'name' => 'Toko Baru',
        'address' => 'Jalan Mawar 10',
        'phone' => '08123456789',
    ])->assertOk()
        ->assertJsonPath('store.address', 'Jalan Mawar 10')
        ->assertJsonPath('store.phone', '08123456789');

    $this->patchJson("/api/v1/stores/{$store->id}", ['name' => 'Ganti Nama'])
        ->assertOk()
        ->assertJsonPath('store.address', 'Jalan Mawar 10')
        ->assertJsonPath('store.phone', '08123456789');

    $this->patchJson("/api/v1/stores/{$store->id}", [
        'name' => 'Ganti Nama', 'address' => null, 'phone' => null,
    ])->assertOk()
        ->assertJsonPath('store.address', null)
        ->assertJsonPath('store.phone', null);
});

it('rejects outlet contact details exceeding the store column limits', function () {
    $store = makeStore();
    Sanctum::actingAs(makeMember($store, 'owner'));

    $this->patchJson("/api/v1/stores/{$store->id}", [
        'name' => 'Toko', 'address' => str_repeat('A', 501), 'phone' => str_repeat('1', 25),
    ])->assertUnprocessable()->assertJsonValidationErrors(['address', 'phone']);

    $this->postJson('/api/v1/stores', [
        'name' => 'Cabang', 'address' => str_repeat('A', 501),
    ])->assertUnprocessable()->assertJsonValidationErrors('address');
});

it('forbids a cashier from renaming their outlet', function () {
    $store = makeStore('Toko');
    $cashier = makeMember($store, 'cashier');
    Sanctum::actingAs($cashier);

    $this->patchJson("/api/v1/stores/{$store->id}", ['name' => 'Hack'])
        ->assertForbidden();

    expect($store->fresh()->name)->toBe('Toko');
});

it('forbids renaming an outlet the user does not belong to', function () {
    $mine = makeStore('Punyaku');
    $owner = makeMember($mine, 'owner');

    $other = Store::factory()->create(['name' => 'Toko Orang']);
    Sanctum::actingAs($owner);

    $this->patchJson("/api/v1/stores/{$other->id}", ['name' => 'Hack'])
        ->assertForbidden();

    expect($other->fresh()->name)->toBe('Toko Orang');
});

it('requires authentication to manage outlets', function () {
    $this->postJson('/api/v1/stores', ['name' => 'X'])->assertUnauthorized();
});
