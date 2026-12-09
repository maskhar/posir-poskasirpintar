<?php

use App\Models\User;

beforeEach(fn () => seedRoles());

it('logs in with email/password and returns a token + store', function () {
    $store = makeStore('Toko Owner Login');
    $user = makeMember($store, 'owner');
    $user->forceFill([
        'email' => 'owner@toko.com',
        'password' => 'rahasia123',
    ])->save();

    $this->postJson('/api/v1/auth/login', [
        'email' => 'owner@toko.com',
        'password' => 'rahasia123',
    ])
        ->assertOk()
        ->assertJsonStructure(['token', 'user' => ['id'], 'stores' => [['id', 'role']]])
        ->assertJsonPath('stores.0.id', $store->id)
        ->assertJsonPath('stores.0.role', 'owner');
});

it('does not create an Owner store when an existing account has no active membership', function () {
    $store = makeStore('Toko Kasir');
    $cashier = makeMember($store, 'cashier');
    $cashier->forceFill(['email' => 'kasir-lepas@toko.com', 'password' => 'rahasia123'])->save();
    $cashier->stores()->detach($store->id);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($store->id);
    $cashier->removeRole('cashier');
    $cashier->forceFill(['current_store_id' => null])->save();

    $this->postJson('/api/v1/auth/login', [
        'email' => 'kasir-lepas@toko.com',
        'password' => 'rahasia123',
    ])->assertOk()
        ->assertJsonCount(0, 'stores')
        ->assertJsonPath('user.current_store_id', null);

    expect($cashier->fresh()->stores()->count())->toBe(0)
        ->and($cashier->fresh()->isSuperadmin())->toBeFalse()
        ->and(\App\Models\Store::query()->where('owner_id', $cashier->id)->exists())->toBeFalse();
});

it('rejects wrong credentials with 422', function () {
    User::factory()->create(['email' => 'owner@toko.com', 'password' => 'rahasia123']);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'owner@toko.com',
        'password' => 'salah',
    ])->assertStatus(422);
});

it('logs into an older mixed-case account with any email capitalization', function () {
    $user = User::factory()->create([
        'email' => 'Owner@Toko.com',
        'password' => 'rahasia123',
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => '  OWNER@TOKO.COM  ',
        'password' => 'rahasia123',
    ])->assertOk()->assertJsonPath('user.id', $user->id);
});

it('refuses ambiguous historical emails that differ only by case', function () {
    User::factory()->create(['email' => 'Owner@Toko.com', 'password' => 'rahasia123']);
    User::factory()->create(['email' => 'owner@toko.com', 'password' => 'rahasia123']);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'OWNER@TOKO.COM',
        'password' => 'rahasia123',
    ])->assertUnprocessable()->assertJsonValidationErrorFor('email');
});

it('lets an authenticated user fetch /auth/me and logout', function () {
    User::factory()->create(['email' => 'owner@toko.com', 'password' => 'rahasia123']);
    $token = $this->postJson('/api/v1/auth/login', [
        'email' => 'owner@toko.com', 'password' => 'rahasia123',
    ])->json('token');

    $this->withToken($token)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonStructure(['user' => ['id'], 'stores']);

    $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
});
