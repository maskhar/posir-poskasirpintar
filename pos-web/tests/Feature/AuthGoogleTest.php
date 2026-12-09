<?php

use App\Contracts\GoogleTokenVerifier;
use App\Models\User;
use Tests\Support\FakeGoogleVerifier;

beforeEach(function () {
    seedRoles();
    config(['platform.public_registration' => true]);
    app()->bind(GoogleTokenVerifier::class, FakeGoogleVerifier::class);
});

it('does not let a new Google account create a store when registration is disabled', function () {
    config(['platform.public_registration' => false]);
    $this->postJson('/api/v1/auth/google', ['id_token' => 'valid:g-999:uninvited@toko.com'])
        ->assertNotFound();
    expect(User::where('email', 'uninvited@toko.com')->exists())->toBeFalse();
});

it('registers a valid new Google account pending onboarding without a store', function () {
    $res = $this->postJson('/api/v1/auth/google', [
        'id_token' => 'valid:g-123:budi@toko.com',
    ])->assertOk();

    $res->assertJsonStructure([
        'token',
        'user' => ['id', 'name', 'email', 'avatar_url', 'current_store_id', 'onboarding_status'],
        'stores', 'onboarding' => ['status', 'draft'],
    ])->assertJsonPath('user.onboarding_status', 'pending')
        ->assertJsonPath('onboarding.status', 'pending')
        ->assertJsonCount(0, 'stores');

    $user = User::where('email', 'budi@toko.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->google_id)->toBe('g-123')
        ->and($user->onboarding_status)->toBe('pending')
        ->and($user->current_store_id)->toBeNull()
        ->and($user->stores()->count())->toBe(0);
});

it('rejects an invalid google id token with 422', function () {
    $this->postJson('/api/v1/auth/google', ['id_token' => 'garbage'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('id_token');
});

it('rejects an unverified google email before creating an account', function () {
    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'unverified:g-123:unverified@toko.com',
    ])->assertStatus(422)->assertJsonValidationErrors('id_token');

    expect(User::where('email', 'unverified@toko.com')->exists())->toBeFalse();
});

it('does not attach a different google subject to an already linked email', function () {
    User::factory()->create([
        'email' => 'budi@toko.com',
        'google_id' => 'g-existing',
    ]);

    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'valid:g-other:budi@toko.com',
    ])->assertStatus(422)->assertJsonValidationErrors('id_token');

    expect(User::where('email', 'budi@toko.com')->sole()->google_id)->toBe('g-existing');
});

it('does not link a verified Google identity to a pre-existing unverified password account', function () {
    $local = User::factory()->unverified()->create([
        'email' => 'claimed@toko.com',
        'google_id' => null,
    ]);

    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'valid:g-google-owner:claimed@toko.com',
    ])->assertUnprocessable()->assertJsonValidationErrorFor('id_token');

    expect($local->fresh()->google_id)->toBeNull()
        ->and(User::where('email', 'claimed@toko.com')->count())->toBe(1);
});

it('links a verified Google identity to the same previously verified local account', function () {
    $local = User::factory()->create(['email' => 'verified@toko.com', 'google_id' => null]);

    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'valid:g-google-owner:verified@toko.com',
    ])->assertOk()->assertJsonPath('user.id', $local->id)
        ->assertJsonPath('user.onboarding_status', 'completed');

    expect($local->fresh()->google_id)->toBe('g-google-owner')
        ->and(User::where('email', 'verified@toko.com')->count())->toBe(1);
});

it('reuses the existing user on repeated google login', function () {
    $payload = ['id_token' => 'valid:g-123:budi@toko.com'];
    $this->postJson('/api/v1/auth/google', $payload)->assertOk();
    $this->postJson('/api/v1/auth/google', $payload)->assertOk();

    expect(User::where('email', 'budi@toko.com')->count())->toBe(1);
});

it('does not provision a store for an existing Google user with no active membership', function () {
    $user = User::factory()->create([
        'email' => 'kasir-lepas@toko.com',
        'google_id' => 'g-detached',
    ]);

    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'valid:g-detached:kasir-lepas@toko.com',
    ])->assertOk()
        ->assertJsonCount(0, 'stores')
        ->assertJsonPath('user.current_store_id', null);

    expect($user->fresh()->stores()->count())->toBe(0)
        ->and($user->fresh()->isSuperadmin())->toBeFalse()
        ->and(\App\Models\Store::query()->where('owner_id', $user->id)->exists())->toBeFalse();
});
