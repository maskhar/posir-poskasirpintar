<?php

use App\Models\Store;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    seedRoles();
    config(['platform.public_registration' => true]);
});

it('lets a detached cashier explicitly start only a new empty tenant from the web', function () {
    $original = makeStore('Toko Lama');
    $cashier = makeMember($original, 'cashier');
    $cashier->stores()->detach($original->id);
    $cashier->forceFill(['current_store_id' => null])->save();

    $this->actingAs($cashier)->get(route('stores.unavailable'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->component('Store/Unavailable')->where('canCreateStore', true));
    $this->post(route('stores.recover'), ['name' => 'Toko Baru', 'address' => 'Jalan Baru'])
        ->assertRedirect(route('stores.select'));

    $new = Store::where('name', 'Toko Baru')->sole();
    expect($new->owner_id)->toBe($cashier->id)
        ->and($new->address)->toBe('Jalan Baru')
        ->and($cashier->fresh()->current_store_id)->toBe($new->id)
        ->and($cashier->stores()->whereKey($original->id)->exists())->toBeFalse()
        ->and($original->fresh()->name)->toBe('Toko Lama');
    $this->get(route('stores.select'))->assertOk()
        ->assertInertia(fn ($page) => $page->component('Store/Select'));
});

it('keeps recovery disabled when public registration is disabled', function () {
    config(['platform.public_registration' => false]);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('stores.unavailable'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->component('Store/Unavailable')->where('canCreateStore', false));
    $this->post(route('stores.recover'), ['name' => 'Toko Baru'])->assertForbidden();
    expect($user->fresh()->stores()->count())->toBe(0);
});

it('blocks pending and deactivated web accounts from store recovery', function () {
    $pending = User::factory()->create(['onboarding_status' => 'pending']);
    $this->actingAs($pending)->post(route('stores.recover'), ['name' => 'Pending'])->assertForbidden();
    $inactive = User::factory()->create(['deactivated_at' => now()]);
    $this->actingAs($inactive)->post(route('stores.recover'), ['name' => 'Inactive'])->assertRedirect(route('login'));
    $this->assertDatabaseMissing('stores', ['name' => 'Pending']);
    $this->assertDatabaseMissing('stores', ['name' => 'Inactive']);
});

it('rejects active cashier membership and preserves existing owner branch flow', function () {
    $original = makeStore();
    $cashier = makeMember($original, 'cashier');
    $this->actingAs($cashier)->post(route('stores.recover'), ['name' => 'Ditolak'])->assertForbidden();
    $owner = makeMember($original, 'owner');
    Sanctum::actingAs($owner);
    $this->postJson('/api/v1/stores', ['name' => 'Cabang Owner'])->assertCreated();
    expect($owner->fresh()->current_store_id)->toBe($original->id);
});

it('recovers a detached account through API without granting prior store access', function () {
    $old = makeStore('Toko Lama');
    $user = makeMember($old, 'cashier');
    $user->stores()->detach($old->id);
    $user->forceFill(['current_store_id' => null])->save();
    Sanctum::actingAs($user);

    $result = $this->postJson('/api/v1/stores', ['name' => 'Baru', 'address' => 'Jalan Merdeka'])
        ->assertCreated()->assertJsonCount(1, 'stores');
    $id = $result->json('store.id');
    expect($user->fresh()->current_store_id)->toBe($id)
        ->and($user->stores()->whereKey($old->id)->exists())->toBeFalse()
        ->and(Store::findOrFail($id)->address)->toBe('Jalan Merdeka');
});

it('blocks API store recovery for pending, disabled or registration-closed accounts', function () {
    $pending = User::factory()->create(['onboarding_status' => 'pending']);
    Sanctum::actingAs($pending);
    $this->postJson('/api/v1/stores', ['name' => 'Pending'])->assertForbidden();

    $inactive = User::factory()->create(['deactivated_at' => now()]);
    Sanctum::actingAs($inactive);
    $this->postJson('/api/v1/stores', ['name' => 'Inactive'])->assertForbidden();

    config(['platform.public_registration' => false]);
    $detached = User::factory()->create();
    Sanctum::actingAs($detached);
    $this->postJson('/api/v1/stores', ['name' => 'Closed'])->assertForbidden();
    $this->assertDatabaseMissing('stores', ['name' => 'Closed']);
});
