<?php

use App\Models\User;

it('searches platform users and stores with a bounded and explicit response', function () {
    $store = makeStore('Kedai Mentari');
    $owner = makeMember($store, 'owner');
    $store->update(['owner_id' => $owner->id]);
    $owner->update(['name' => 'Rina Pemilik', 'email' => 'rina@example.test']);
    $cashier = makeMember($store, 'cashier');
    $cashier->update(['name' => 'Kasir Rina', 'email' => 'kasir.rina@example.test']);
    $superadmin = makeSuperadmin();

    $response = $this->actingAs($superadmin)
        ->getJson(route('admin.dashboard.search', ['q' => 'Rina']))
        ->assertOk()
        ->assertJsonPath('query', 'Rina')
        ->assertJsonCount(2, 'users')
        ->assertJsonCount(1, 'stores')
        ->assertJsonPath('stores.0.name', 'Kedai Mentari')
        ->assertJsonPath('stores.0.owner.email', 'rina@example.test')
        ->assertJsonPath('users.0.stores.0.role', 'cashier')
        ->assertJsonPath('users.1.stores.0.role', 'owner');

    expect($response->json('users.0'))->not->toHaveKey('password')
        ->and($response->json('stores.0.owner'))->not->toHaveKey('password')
        ->and($response->json('stores.0.member_count'))->toBe(2);
});

it('does not return other account data to a normal store user', function () {
    $store = makeStore('Toko Rahasia');
    $owner = makeMember($store, 'owner');

    $this->actingAs($owner)
        ->getJson(route('admin.dashboard.search', ['q' => 'Rahasia']))
        ->assertForbidden();
});

it('requires a bounded search term', function () {
    $superadmin = makeSuperadmin();

    $empty = $this->actingAs($superadmin)->getJson('/admin/pencarian?q=');
    expect($empty->status())->toBe(422);

    $tooLong = $this->actingAs($superadmin)->getJson(route('admin.dashboard.search', ['q' => str_repeat('x', 101)]));
    expect($tooLong->status())->toBe(422);

    $whitespace = $this->actingAs($superadmin)->getJson(route('admin.dashboard.search', ['q' => '  ']));
    expect($whitespace->status())->toBe(422);
});

it('caps both result lists at eight rows', function () {
    $superadmin = makeSuperadmin();

    for ($index = 0; $index < 10; $index++) {
        $user = User::factory()->create([
            'name' => 'Search User '.$index,
            'email' => 'search'.$index.'@example.test',
        ]);
        $store = makeStore('Search Store '.$index);
        $store->update(['owner_id' => $user->id]);
    }

    $this->actingAs($superadmin)
        ->getJson(route('admin.dashboard.search', ['q' => 'Search']))
        ->assertOk()
        ->assertJsonCount(8, 'users')
        ->assertJsonCount(8, 'stores');
});
