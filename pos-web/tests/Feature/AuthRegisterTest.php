<?php

use App\Models\User;

beforeEach(fn () => seedRoles());

beforeEach(fn () => config(['platform.public_registration' => true]));

it('disables public API registration by default', function () {
    config(['platform.public_registration' => false]);
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Anon', 'email' => 'anon@example.test', 'password' => 'secret-12345',
    ])->assertNotFound();
});

it('rate limits public API signup', function () {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/v1/auth/register', [])->assertUnprocessable();
    }
    $this->postJson('/api/v1/auth/register', [])->assertTooManyRequests();
});

it('registers a new account pending onboarding without prematurely creating a store', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sari Warung',
        'email' => 'sari@warung.com',
        'password' => 'rahasia123',
    ])
        ->assertCreated()
        ->assertJsonStructure(['token', 'user' => ['id', 'onboarding_status'], 'stores', 'onboarding' => ['status', 'draft']])
        ->assertJsonPath('user.onboarding_status', 'pending')
        ->assertJsonPath('onboarding.status', 'pending')
        ->assertJsonCount(0, 'stores');

    $user = User::where('email', 'sari@warung.com')->firstOrFail();
    expect($user->stores()->count())->toBe(0)
        ->and($user->current_store_id)->toBeNull();
});

it('enforces the same eight-character minimum as web registration', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sari Warung',
        'email' => 'short-password@warung.com',
        'password' => '1234567',
    ])->assertUnprocessable()->assertJsonValidationErrorFor('password');

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sari Warung',
        'email' => 'minimum-password@warung.com',
        'password' => '12345678',
    ])->assertCreated();
});

it('normalizes email casing and whitespace during API registration', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sari Warung',
        'email' => '  SARI@WARUNG.COM  ',
        'password' => 'rahasia123',
    ])->assertCreated()->assertJsonPath('user.email', 'sari@warung.com');

    expect(User::query()->where('email', 'sari@warung.com')->count())->toBe(1);
});

it('refuses registration when historical email differs only by case', function () {
    User::factory()->create(['email' => 'Sari@Warung.com']);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sari Kedua',
        'email' => 'SARI@WARUNG.COM',
        'password' => 'rahasia123',
    ])->assertUnprocessable()->assertJsonValidationErrorFor('email');
});

it('rejects registration with a duplicate email (422)', function () {
    User::factory()->create(['email' => 'sari@warung.com']);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Sari Lagi',
        'email' => 'sari@warung.com',
        'password' => 'rahasia123',
    ])->assertStatus(422)->assertJsonValidationErrorFor('email');
});

it('requires name, email, and password', function () {
    $this->postJson('/api/v1/auth/register', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email', 'password']);
});
