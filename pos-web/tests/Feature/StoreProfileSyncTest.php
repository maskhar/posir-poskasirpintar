<?php

use App\Models\Store;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function (): void {
    Storage::fake('public');
    $this->store = makeStore('Outlet Profil');
    $this->owner = makeMember($this->store, 'owner');
    $this->store->forceFill(['owner_id' => $this->owner->id])->save();
    $this->cashier = makeMember($this->store, 'cashier');
});

it('serves the same outlet profile to its owner and cashier', function (): void {
    Sanctum::actingAs($this->owner);
    $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->getJson("/api/v1/stores/{$this->store->id}/profile")
        ->assertOk()
        ->assertJsonPath('store_id', $this->store->id)
        ->assertJsonPath('name', 'Outlet Profil')
        ->assertJsonPath('owner_name', $this->owner->name)
        ->assertJsonPath('logo_url', null)
        ->assertJsonPath('logo_configured', false);

    Sanctum::actingAs($this->cashier);
    $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->getJson("/api/v1/stores/{$this->store->id}/profile")
        ->assertOk()
        ->assertJsonPath('owner_name', $this->owner->name);
});

it('persists profile fields and uploads logo to store-scoped storage', function (): void {
    Sanctum::actingAs($this->owner);
    $response = $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->post("/api/v1/stores/{$this->store->id}/profile", [
            '_method' => 'PUT',
            'name' => 'Kedai Bimo',
            'owner_name' => 'Bimo Kharismantoro',
            'logo' => UploadedFile::fake()->image('logo.png', 160, 160),
        ]);

    $response->assertOk()
        ->assertJsonPath('store_id', $this->store->id)
        ->assertJsonPath('name', 'Kedai Bimo')
        ->assertJsonPath('owner_name', 'Bimo Kharismantoro')
        ->assertJsonPath('logo_configured', true);

    $fresh = $this->store->fresh();
    expect($fresh->name)->toBe('Kedai Bimo')
        ->and($fresh->owner_name)->toBe('Bimo Kharismantoro')
        ->and($fresh->logo_path)->toStartWith("media/stores/{$this->store->id}/profile/");
    Storage::disk('public')->assertExists($fresh->logo_path);

    Sanctum::actingAs($this->cashier);
    $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->getJson("/api/v1/stores/{$this->store->id}/profile")
        ->assertOk()
        ->assertJsonPath('name', 'Kedai Bimo')
        ->assertJsonPath('owner_name', 'Bimo Kharismantoro')
        ->assertJsonPath('logo_url', $response->json('logo_url'))
        ->assertJsonPath('logo_configured', true);
});

it('restricts profile writes to an owner and rejects cross-store profile reads', function (): void {
    Sanctum::actingAs($this->cashier);
    $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->post("/api/v1/stores/{$this->store->id}/profile", [
            '_method' => 'PUT', 'name' => 'Kasir mengubah',
        ])->assertForbidden();
    expect($this->store->fresh()->name)->toBe('Outlet Profil');

    $otherStore = Store::factory()->create(['name' => 'Outlet lain']);
    Sanctum::actingAs($this->owner);
    $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->getJson("/api/v1/stores/{$otherStore->id}/profile")
        ->assertForbidden();
});

it('replaces or removes the old logo only after profile update succeeds', function (): void {
    Sanctum::actingAs($this->owner);
    $this->withHeader('X-Store-Id', (string) $this->store->id)
        ->post("/api/v1/stores/{$this->store->id}/profile", [
            '_method' => 'PUT', 'name' => 'Outlet Profil',
            'logo' => UploadedFile::fake()->image('first.png', 32, 32),
        ])->assertOk();
    $oldPath = $this->store->fresh()->logo_path;

    $this->post("/api/v1/stores/{$this->store->id}/profile", [
        '_method' => 'PUT', 'name' => 'Outlet Profil', 'remove_logo' => '1',
    ])->assertOk()->assertJsonPath('logo_url', null);
    $this->getJson("/api/v1/stores/{$this->store->id}/profile")
        ->assertOk()->assertJsonPath('logo_configured', true);

    Storage::disk('public')->assertMissing($oldPath);
    expect($this->store->fresh()->logo_path)->toBeNull();
});
