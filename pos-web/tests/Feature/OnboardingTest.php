<?php

use App\Models\BusinessProfile;
use App\Models\Store;
use App\Models\User;

beforeEach(function () {
    seedRoles();
    config(['platform.public_registration' => true]);
});

function onboardingPayload(array $overrides = []): array
{
    return array_merge([
        'owner_name' => 'Sari Pemilik',
        'owner_phone' => '08123456789',
        'business_name' => 'Kedai Sari',
        'business_type' => 'cafe',
        'store_name' => 'Kedai Sari Cabang Utama',
        'store_address' => 'Jl. Contoh No. 1',
        'store_phone' => '0215550101',
    ], $overrides);
}

function pendingOnboardingToken(): array
{
    $response = test()->postJson('/api/v1/auth/register', [
        'name' => 'Sari', 'email' => 'sari-onboarding@example.test', 'password' => 'rahasia123',
    ])->assertCreated();

    return [$response->json('token'), User::where('email', 'sari-onboarding@example.test')->firstOrFail()];
}

it('blocks a pending account from business and sync APIs but allows auth and onboarding', function () {
    [$token] = pendingOnboardingToken();

    $this->withToken($token)->getJson('/api/v1/sync/pull?entity=products&since=0')
        ->assertForbidden()
        ->assertJsonPath('code', 'onboarding_required');
    $this->withToken($token)->postJson('/api/v1/sync/push', ['changes' => []])
        ->assertForbidden()->assertJsonPath('code', 'onboarding_required');
    $this->withToken($token)->getJson('/api/v1/stores')
        ->assertForbidden()->assertJsonPath('code', 'onboarding_required');

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()
        ->assertJsonPath('user.onboarding_status', 'pending');
    $this->withToken($token)->getJson('/api/v1/onboarding')->assertOk()
        ->assertJsonPath('status', 'pending');
});

it('persists a partial draft and resumes it from a later request', function () {
    [$token, $user] = pendingOnboardingToken();
    $draft = onboardingPayload();
    unset($draft['store_phone']);

    $this->withToken($token)->putJson('/api/v1/onboarding', $draft + ['role' => 'superadmin'])
        ->assertOk()->assertJsonPath('draft.business_name', 'Kedai Sari');

    expect($user->fresh()->onboarding_data)->toMatchArray($draft);
    expect($user->fresh()->onboarding_data)->not->toHaveKey('role');
    $this->withToken($token)->getJson('/api/v1/onboarding')->assertOk()
        ->assertJsonPath('draft.store_address', 'Jl. Contoh No. 1');
});

it('validates final setup and completes atomically as an Owner exactly once', function () {
    [$token, $user] = pendingOnboardingToken();

    $this->withToken($token)->postJson('/api/v1/onboarding/complete')
        ->assertUnprocessable()->assertJsonValidationErrors(['business_name', 'store_address']);
    expect($user->fresh()->stores()->count())->toBe(0);

    $this->withToken($token)->putJson('/api/v1/onboarding', onboardingPayload())->assertOk();
    $this->withToken($token)->postJson('/api/v1/onboarding/complete')->assertOk()
        ->assertJsonPath('user.onboarding_status', 'completed')
        ->assertJsonPath('stores.0.role', 'owner')
        ->assertJsonPath('stores.0.name', 'Kedai Sari Cabang Utama');

    $this->withToken($token)->postJson('/api/v1/onboarding/complete')->assertOk()
        ->assertJsonCount(1, 'stores');

    $store = Store::query()->where('owner_id', $user->id)->sole();
    expect($user->fresh()->stores()->count())->toBe(1)
        ->and($store->address)->toBe('Jl. Contoh No. 1')
        ->and($store->phone)->toBe('0215550101')
        ->and(BusinessProfile::where('owner_id', $user->id)->sole()->type)->toBe('cafe');
});

it('keeps existing accounts outside onboarding and does not create a second Owner store', function () {
    $store = makeStore('Toko Lama');
    $owner = makeMember($store, 'owner');
    $owner->forceFill(['email' => 'existing-owner@example.test', 'password' => 'rahasia123'])->save();

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'existing-owner@example.test', 'password' => 'rahasia123',
    ])->assertOk()->assertJsonPath('user.onboarding_status', 'completed');

    $this->withToken($response->json('token'))->getJson('/api/v1/sync/pull?entity=products&since=0')
        ->assertOk();
    expect($owner->fresh()->stores()->count())->toBe(1);
});
