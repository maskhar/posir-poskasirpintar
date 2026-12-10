<?php

use App\Models\Store;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    seedRoles();
    config(['platform.public_registration' => true]);
});

it('does not convert a detached cashier account into an Owner through web recovery', function () {
    $original = makeStore('Toko Lama');
    $cashier = makeMember($original, 'cashier');
    $cashier->stores()->detach($original->id);
    $cashier->forceFill(['current_store_id' => null])->save();

    $this->actingAs($cashier)->get(route('stores.unavailable'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->component('Store/Unavailable')->where('canCreateStore', false)
            ->where('creationMessage', 'Akun ini tidak memiliki outlet aktif dan tidak dapat dipulihkan otomatis menjadi Owner. Hubungi Superadmin; setelah akun lama dihapus permanen, daftar ulang untuk memulai dari awal.'));
    $this->post(route('stores.recover'), ['name' => 'Toko Baru', 'address' => 'Jalan Baru'])
        ->assertForbidden();

    $this->assertDatabaseMissing('stores', ['name' => 'Toko Baru']);
    expect($cashier->fresh()->current_store_id)->toBeNull()
        ->and($cashier->stores()->whereKey($original->id)->exists())->toBeFalse()
        ->and($original->fresh()->name)->toBe('Toko Lama');
});

it('keeps recovery disabled when public registration is disabled', function () {
    config(['platform.public_registration' => false]);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('stores.unavailable'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->component('Store/Unavailable')->where('canCreateStore', false)->has('creationMessage'));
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

it('shows a localized subscription message when an owner opens self-service outlet creation', function () {
    $store = makeStore();
    $owner = makeMember($store, 'owner');
    $owner->forceFill(['onboarding_status' => 'completed'])->save();

    $this->actingAs($owner)->get(route('stores.create'))
        ->assertRedirect(route('stores.select'))
        ->assertSessionHas('error', 'Paket gratis mencakup 1 outlet. Outlet tambahan memerlukan langganan aktif. Outlet dan data yang sudah ada tetap dapat digunakan.');
});

it('shows the current outlet and a clear subscription notice without an add-outlet link', function () {
    $store = makeStore();
    $owner = makeMember($store, 'owner');
    $owner->forceFill(['onboarding_status' => 'completed'])->save();

    $this->actingAs($owner)->get(route('stores.select'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Store/Select')
            ->where('canCreateStore', false)
            ->where('creationMessage', 'Paket gratis mencakup 1 outlet. Outlet tambahan memerlukan langganan aktif. Outlet dan data yang sudah ada tetap dapat digunakan.'));
});

it('rejects cashier recovery and unpaid owner branch creation', function () {
    $original = makeStore();
    $cashier = makeMember($original, 'cashier');
    $this->actingAs($cashier)->post(route('stores.recover'), ['name' => 'Ditolak'])->assertForbidden();
    $owner = makeMember($original, 'owner');
    Sanctum::actingAs($owner);
    $this->postJson('/api/v1/stores', ['name' => 'Cabang Owner'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Paket gratis mencakup 1 outlet. Outlet tambahan memerlukan langganan aktif. Outlet dan data yang sudah ada tetap dapat digunakan.');
    $this->assertDatabaseMissing('stores', ['name' => 'Cabang Owner']);
    expect($owner->fresh()->current_store_id)->toBe($original->id);
});

it('does not convert a detached account into an Owner through API recovery', function () {
    $old = makeStore('Toko Lama');
    $user = makeMember($old, 'cashier');
    $user->stores()->detach($old->id);
    $user->forceFill(['current_store_id' => null])->save();
    Sanctum::actingAs($user);

    $this->postJson('/api/v1/stores', ['name' => 'Baru', 'address' => 'Jalan Merdeka'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Akun ini tidak memiliki outlet aktif dan tidak dapat dipulihkan otomatis menjadi Owner. Hubungi Superadmin; setelah akun lama dihapus permanen, daftar ulang untuk memulai dari awal.');
    $this->assertDatabaseMissing('stores', ['name' => 'Baru']);
    expect($user->fresh()->current_store_id)->toBeNull()
        ->and($user->stores()->whereKey($old->id)->exists())->toBeFalse()
        ->and(Store::find($old->id)->name)->toBe('Toko Lama');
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
