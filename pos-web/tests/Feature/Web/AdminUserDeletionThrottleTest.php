<?php

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    config(['store_lifecycle.destructive_enabled' => true]);
    Cache::store('array')->flush();
    Storage::fake('public');
    Storage::fake('local');
});

it('keeps impact previews from consuming the permanent-delete request limit', function () {
    $admin = makeSuperadmin();
    $target = User::factory()->create();

    foreach (range(1, 3) as $_) {
        $this->actingAs($admin)
            ->getJson(route('admin.users.deletion-impact', $target))
            ->assertOk();
    }

    // Deliberately invalid payload reaches Laravel validation, but cannot
    // invoke the deletion action. It must not be rejected by preview traffic.
    $this->actingAs($admin)
        ->delete(route('admin.users.delete-permanent', $target), [])
        ->assertSessionHasErrors(['confirmation_email', 'confirmation_phrase', 'impact_fingerprint', 'password']);

    expect($target->fresh())->not->toBeNull();
});

it('rate limits repeated permanent-delete requests independently of previews', function () {
    $admin = makeSuperadmin();
    $target = User::factory()->create();

    $this->actingAs($admin)
        ->getJson(route('admin.users.deletion-impact', $target))
        ->assertOk();

    foreach (range(1, 2) as $_) {
        $this->actingAs($admin)
            ->delete(route('admin.users.delete-permanent', $target), [])
            ->assertSessionHasErrors('confirmation_email');
    }

    $this->actingAs($admin)
        ->delete(route('admin.users.delete-permanent', $target), [])
        ->assertTooManyRequests();

    expect($target->fresh())->not->toBeNull();
});
