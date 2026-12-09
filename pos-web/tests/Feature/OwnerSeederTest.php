<?php

use App\Models\User;
use Database\Seeders\OwnerSeeder;
use Illuminate\Support\Facades\Hash;

beforeEach(fn () => seedRoles());

it('does not create a demo owner without explicit credentials', function () {
    config(['platform.owner_seed.email' => null, 'platform.owner_seed.password' => null]);
    $this->seed(OwnerSeeder::class);
    expect(User::query()->count())->toBe(0);
});

it('creates owner once and keeps password after future seed runs', function () {
    config(['platform.owner_seed.name' => 'Pemilik', 'platform.owner_seed.email' => 'owner@carubra.local', 'platform.owner_seed.password' => 'new-initial-password']);
    $this->seed(OwnerSeeder::class);
    $user = User::query()->sole();
    expect($user->current_store_id)->not->toBeNull();

    $user->forceFill(['password' => Hash::make('changed-password')])->save();
    $this->seed(OwnerSeeder::class);
    expect(User::query()->count())->toBe(1)
        ->and(Hash::check('changed-password', $user->refresh()->password))->toBeTrue();
});
