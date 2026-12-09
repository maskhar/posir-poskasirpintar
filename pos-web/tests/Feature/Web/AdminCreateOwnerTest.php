<?php

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;

it('lets a superadmin create an owner with their first store', function () {
    $superadmin = makeSuperadmin();

    $this->actingAs($superadmin)
        ->post(route('admin.users.store'), [
            'name' => 'Owner Baru',
            'email' => 'OWNER-BARU@Example.Test',
            'store_name' => 'Kedai Baru',
            'password' => 'password-awal-aman',
            'password_confirmation' => 'password-awal-aman',
        ])
        ->assertRedirect(route('admin.users.index'))
        ->assertSessionHas('success');

    $owner = User::query()->where('email', 'owner-baru@example.test')->firstOrFail();
    $store = Store::query()->where('owner_id', $owner->id)->firstOrFail();

    expect($owner->name)->toBe('Owner Baru')
        ->and($owner->current_store_id)->toBe($store->id)
        ->and(Hash::check('password-awal-aman', $owner->password))->toBeTrue()
        ->and($owner->stores()->whereKey($store->id)->firstOrFail()->pivot->role)->toBe('owner');

    $this->actingAs($superadmin)
        ->get(route('admin.users.index', ['q' => 'owner-baru@example.test']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('users.data', 1)
            ->where('users.data.0.owned_stores_count', 1)
            ->where('users.data.0.stores.0.id', $store->id)
            ->where('users.data.0.stores.0.role', 'owner'));
});

it('requires unique email and matching long password confirmation', function () {
    $superadmin = makeSuperadmin();
    User::factory()->create(['email' => 'Used@Example.Test']);

    $this->actingAs($superadmin)
        ->from(route('admin.users.index'))
        ->post(route('admin.users.store'), [
            'name' => 'Owner Baru',
            'email' => 'used@EXAMPLE.test',
            'store_name' => 'Kedai Baru',
            'password' => 'short',
            'password_confirmation' => 'different',
        ])
        ->assertSessionHasErrors(['email', 'password']);

    expect(User::query()->count())->toBe(2)
        ->and(Store::query()->count())->toBe(0);
});

it('shows which store a cashier belongs to in the platform user list', function () {
    $superadmin = makeSuperadmin();
    $store = makeStore('Kedai Pagi');
    $cashier = makeMember($store, 'cashier');

    $this->actingAs($superadmin)
        ->get(route('admin.users.index', ['q' => $cashier->email]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('users.data', 1)
            ->where('users.data.0.stores.0.id', $store->id)
            ->where('users.data.0.stores.0.name', 'Kedai Pagi')
            ->where('users.data.0.stores.0.role', 'cashier'));
});

it('does not allow ordinary owners to create platform owners', function () {
    $store = makeStore('Toko A');
    $owner = makeMember($store, 'owner');

    $this->actingAs($owner)
        ->post(route('admin.users.store'), [
            'name' => 'Owner Ilegal',
            'email' => 'ilegal@example.test',
            'store_name' => 'Toko Ilegal',
            'password' => 'password-awal-aman',
            'password_confirmation' => 'password-awal-aman',
        ])
        ->assertForbidden();

    $this->assertDatabaseMissing('users', ['email' => 'ilegal@example.test']);
});

it('redirects guests away from owner creation', function () {
    $this->post(route('admin.users.store'), [])->assertRedirect(route('login'));
});
