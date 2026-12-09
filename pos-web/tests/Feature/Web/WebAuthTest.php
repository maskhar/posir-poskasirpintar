<?php

use App\Models\Store;
use App\Models\User;
use Laravel\Socialite\Facades\Socialite;

beforeEach(function () {
    seedRoles();
    config(['platform.public_registration' => true]);
});

it('hides web signup when platform provisioning is enabled', function () {
    config(['platform.public_registration' => false]);
    $this->get('/daftar')->assertNotFound();
    $this->post('/daftar', [])->assertNotFound();
});

it('registers a pending user who can finish first store setup', function () {
    $this->post(route('register'), [
        'name' => 'Ani',
        'email' => 'ani@contoh.test',
        'password' => 'rahasia-sekali',
        'password_confirmation' => 'rahasia-sekali',
    ])->assertRedirect(route('onboarding.show'));

    $user = User::where('email', 'ani@contoh.test')->sole();

    $this->assertAuthenticatedAs($user);

    expect($user->onboarding_status)->toBe('pending')
        ->and($user->current_store_id)->toBeNull()
        ->and($user->stores()->count())->toBe(0);
});

it('normalizes web signup email and rejects case-variant duplicates', function () {
    User::factory()->create(['email' => 'Existing@Contoh.test']);

    $this->post(route('register'), [
        'name' => 'Ani',
        'email' => '  ANI@CONTOH.TEST  ',
        'password' => 'rahasia-sekali',
        'password_confirmation' => 'rahasia-sekali',
    ])->assertRedirect(route('onboarding.show'));

    expect(User::query()->where('email', 'ani@contoh.test')->count())->toBe(1);

    $this->post(route('logout'))->assertRedirect(route('home'));

    $this->post(route('register'), [
        'name' => 'Duplicate',
        'email' => 'EXISTING@CONTOH.TEST',
        'password' => 'rahasia-sekali',
        'password_confirmation' => 'rahasia-sekali',
    ])->assertSessionHasErrors('email');
});

it('logs a user in with their password', function () {
    $store = Store::factory()->create();
    $user = User::factory()->create([
        'current_store_id' => $store->id,
        'email' => 'ani@contoh.test',
        'password' => 'rahasia-sekali',
    ]);
    $store->forceFill(['owner_id' => $user->id])->save();
    $user->stores()->attach($store->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($store->id);
    $user->assignRole('owner');

    $this->post(route('login'), [
        'email' => 'ani@contoh.test',
        'password' => 'rahasia-sekali',
    ])->assertRedirect(route('stores.select'));

    $this->assertAuthenticatedAs($user);
});

it('logs into an older mixed-case account despite different email case', function () {
    $store = Store::factory()->create();
    $user = User::factory()->create([
        'current_store_id' => $store->id,
        'email' => 'Ani@Contoh.test',
        'password' => 'rahasia-sekali',
    ]);
    $store->forceFill(['owner_id' => $user->id])->save();
    $user->stores()->attach($store->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($store->id);
    $user->assignRole('owner');

    $this->post(route('login'), [
        'email' => '  ANI@CONTOH.TEST  ',
        'password' => 'rahasia-sekali',
    ])->assertRedirect(route('stores.select'));

    $this->assertAuthenticatedAs($user);
});

it('redirects an existing account without active store access to a safe page without creating ownership', function () {
    $store = Store::factory()->create();
    $cashier = makeMember($store, 'cashier');
    $cashier->forceFill(['email' => 'kasir-lepas@contoh.test', 'password' => 'rahasia-sekali'])->save();
    $cashier->stores()->detach($store->id);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($store->id);
    $cashier->removeRole('cashier');
    $cashier->forceFill(['current_store_id' => null])->save();

    $this->post(route('login'), [
        'email' => 'kasir-lepas@contoh.test',
        'password' => 'rahasia-sekali',
    ])->assertRedirect(route('stores.unavailable'));

    $this->assertAuthenticatedAs($cashier);
    $this->get(route('stores.unavailable'))
        ->assertOk()
        ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->component('Store/Unavailable'));

    expect($cashier->fresh()->stores()->count())->toBe(0)
        ->and($cashier->fresh()->isSuperadmin())->toBeFalse()
        ->and(Store::query()->where('owner_id', $cashier->id)->exists())->toBeFalse();
});

it('refuses a wrong password without saying which field was wrong', function () {
    User::factory()->create(['email' => 'ani@contoh.test', 'password' => 'rahasia-sekali']);

    $this->post(route('login'), [
        'email' => 'ani@contoh.test',
        'password' => 'salah',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('throttles repeated login attempts', function () {
    User::factory()->create(['email' => 'ani@contoh.test', 'password' => 'rahasia-sekali']);

    foreach (range(1, 5) as $ignored) {
        $this->post(route('login'), ['email' => 'ani@contoh.test', 'password' => 'salah']);
    }

    // Percobaan ke-6 ditolak sebelum password-nya sempat dicek, jadi form ini
    // tidak bisa dipakai menebak password satu per satu.
    $this->post(route('login'), ['email' => 'ani@contoh.test', 'password' => 'rahasia-sekali'])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('logs out and clears the session', function () {
    $store = makeStore();
    $user = makeMember($store, 'owner');

    $this->actingAs($user)->post(route('logout'))->assertRedirect(route('home'));

    $this->assertGuest();
});

it('signs a new user in through google oauth', function () {
    config()->set('services.google.client_secret', 'rahasia-google');

    fakeSocialite('google-123', 'ani@contoh.test', 'Ani');

    $this->get(route('google.callback'))->assertRedirect(route('onboarding.show'));

    $user = User::where('email', 'ani@contoh.test')->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->google_id)->toBe('google-123')
        ->and($user->onboarding_status)->toBe('pending')
        ->and($user->stores()->count())->toBe(0);
});

it('links google to an account that already registered with a password', function () {
    config()->set('services.google.client_secret', 'rahasia-google');

    $existing = User::factory()->create([
        'email' => 'ani@contoh.test',
        'password' => 'rahasia-sekali',
    ]);
    $store = Store::factory()->create(['owner_id' => $existing->id]);
    $existing->forceFill(['current_store_id' => $store->id])->save();
    $existing->stores()->attach($store->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($store->id);
    $existing->assignRole('owner');

    fakeSocialite('google-123', 'ani@contoh.test', 'Ani');

    $this->get(route('google.callback'))->assertRedirect(route('stores.select'));

    // Satu email = satu user: OAuth tidak boleh membuat akun kedua yang
    // datanya terpisah dari toko yang sudah ada.
    expect(User::where('email', 'ani@contoh.test')->count())->toBe(1)
        ->and($existing->fresh()->google_id)->toBe('google-123');
});

it('does not auto-link Google to an unverified password account with matching email', function () {
    config()->set('services.google.client_secret', 'rahasia-google');
    $existing = User::factory()->unverified()->create([
        'email' => 'unverified-owner@contoh.test',
        'password' => 'rahasia-sekali',
    ]);

    fakeSocialite('google-owner', 'unverified-owner@contoh.test', 'Pemilik');

    $this->get(route('google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect($existing->fresh()->google_id)->toBeNull()
        ->and(User::where('email', 'unverified-owner@contoh.test')->count())->toBe(1);
});

it('does not provision a store for an existing Google account without active store access', function () {
    config()->set('services.google.client_secret', 'rahasia-google');
    $cashier = User::factory()->create([
        'name' => 'Kasir Lepas',
        'email' => 'kasir-lepas@contoh.test',
        'password' => 'rahasia-sekali',
        'google_id' => 'google-detached',
    ]);

    fakeSocialite('google-detached', 'kasir-lepas@contoh.test', 'Kasir Lepas');

    $this->get(route('google.callback'))->assertRedirect(route('stores.unavailable'));
    $this->assertAuthenticatedAs($cashier);
    expect($cashier->fresh()->stores()->count())->toBe(0)
        ->and(Store::query()->where('owner_id', $cashier->id)->exists())->toBeFalse();
});

it('routes a superadmin without a store to the platform dashboard after Google login', function () {
    config()->set('services.google.client_secret', 'rahasia-google');
    $admin = makeSuperadmin([
        'email' => 'admin@contoh.test',
        'google_id' => 'google-admin',
    ]);

    fakeSocialite('google-admin', 'admin@contoh.test', 'Platform Admin');

    $this->get(route('google.callback'))->assertRedirect(route('admin.dashboard'));
    $this->assertAuthenticatedAs($admin);
    expect($admin->fresh()->stores()->count())->toBe(0);
});

it('does not allow an unverified google email to sign in or link an account', function () {
    config()->set('services.google.client_secret', 'rahasia-google');
    $existing = User::factory()->create(['email' => 'ani@contoh.test', 'password' => 'rahasia-sekali']);

    fakeSocialite('google-123', 'ani@contoh.test', 'Ani', verified: false);

    $this->get(route('google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect($existing->fresh()->google_id)->toBeNull();
});

it('does not link an email already linked to a different google subject', function () {
    config()->set('services.google.client_secret', 'rahasia-google');
    $existing = User::factory()->create([
        'email' => 'ani@contoh.test',
        'google_id' => 'google-old',
    ]);

    fakeSocialite('google-new', 'ani@contoh.test', 'Ani');

    $this->get(route('google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
    expect($existing->fresh()->google_id)->toBe('google-old');
});

it('sends the user back to login when google fails', function () {
    config()->set('services.google.client_secret', 'rahasia-google');

    Socialite::shouldReceive('driver->user')->andThrow(new RuntimeException('invalid state'));

    $this->get(route('google.callback'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error');

    $this->assertGuest();
});

it('hides the google route when no client secret is configured', function () {
    config()->set('services.google.client_secret', null);

    $this->get(route('google.redirect'))->assertNotFound();
    $this->get(route('google.callback'))->assertNotFound();
});

/** Socialite palsu dengan klaim seperlunya (Socialite tidak punya ::fake()). */
function fakeSocialite(string $id, string $email, string $name, bool $verified = true): void
{
    $socialiteUser = Laravel\Socialite\Two\User::fake([
        'id' => $id,
        'email' => $email,
        'name' => $name,
        'avatar' => 'https://lh3.google.test/foto.jpg',
        'email_verified' => $verified,
    ]);

    Socialite::shouldReceive('driver->user')->andReturn($socialiteUser);
}
