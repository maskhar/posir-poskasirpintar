<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->store = Store::factory()->create(['owner_id' => $this->owner->id]);
    seedRoles();
    $this->owner->stores()->attach($this->store->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    $this->owner->assignRole('owner');
    $this->owner->update(['current_store_id' => $this->store->id]);
    $this->superadmin = makeSuperadmin();
});

it('archives store without deleting stock or exposing private uploads and blocks old tenant sync', function () {
    $product = webProduct($this->store, $this->owner);
    $this->actingAs($this->superadmin)->post(route('admin.stores.archive', $this->store), ['confirmation' => 'ARSIPKAN'])->assertRedirect();

    expect($this->store->fresh()->archived_at)->not->toBeNull();
    expect(Product::withoutGlobalScopes()->find($product->id))->not->toBeNull();
    $this->actingAs($this->superadmin)->get(route('admin.stores.show', $this->store))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Stores/Show')->where('store.archived_at', fn ($timestamp) => $timestamp !== null)
            ->has('products.data', 1));

    $this->actingAs($this->owner)->get(route('dashboard'))->assertForbidden();
    $this->postJson('/api/v1/sync/push', ['changes' => []], ['X-Store-Id' => (string) $this->store->id])->assertForbidden();
    $this->getJson('/api/v1/sync/pull?entity=products&since=0', ['X-Store-Id' => (string) $this->store->id])->assertForbidden();
    $this->patchJson('/api/v1/stores/'.$this->store->id, ['name' => 'Paksa ubah'])->assertForbidden();
    $this->getJson('/api/v1/stores')->assertJsonCount(0, 'stores');
    $this->getJson('/api/v1/auth/me')->assertJsonCount(0, 'stores')->assertJsonPath('user.current_store_id', null);
});

it('creates separate empty store after archiving, keeps old data, only copies selected members', function () {
    $product = webProduct($this->store, $this->owner);
    $selected = makeMember($this->store, 'cashier');
    $omitted = makeMember($this->store, 'cashier');
    $this->actingAs($this->superadmin)->post(route('admin.stores.archive', $this->store), ['confirmation' => 'ARSIPKAN'])->assertRedirect();
    $this->post(route('admin.stores.fresh', $this->store), ['name' => 'Toko Baru', 'member_ids' => [$selected->id]])->assertRedirect();

    $newStore = Store::query()->where('name', 'Toko Baru')->firstOrFail();
    expect($newStore->id)->not->toBe($this->store->id);
    expect($newStore->users()->whereKey($this->owner->id)->exists())->toBeTrue();
    expect($newStore->users()->whereKey($selected->id)->exists())->toBeTrue();
    expect($newStore->users()->whereKey($omitted->id)->exists())->toBeFalse();
    expect(Product::withoutGlobalScopes()->where('store_id', $newStore->id)->count())->toBe(0);
    expect(Product::withoutGlobalScopes()->find($product->id))->not->toBeNull();
    $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();
    $this->post(route('stores.switch', $this->store))->assertForbidden();
    $this->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('auth.stores', fn ($stores) => collect($stores)->pluck('id')->all() === [$newStore->id]));
});

it('requires explicit archive confirmation and rejects fresh store from active store', function () {
    $this->actingAs($this->superadmin)->post(route('admin.stores.archive', $this->store), ['confirmation' => 'no'])->assertSessionHasErrors('confirmation');
    expect($this->store->fresh()->archived_at)->toBeNull();
    $this->post(route('admin.stores.fresh', $this->store), ['name' => 'No'])->assertStatus(422);
});

it('transfers ownership and revokes only old store role while preserving history and other-store access', function () {
    $product = webProduct($this->store, $this->owner);
    $otherStore = Store::factory()->create(['owner_id' => $this->owner->id]);
    $this->owner->stores()->attach($otherStore->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    $this->owner->assignRole('owner');
    $replacement = makeMember($otherStore, 'owner');

    $this->actingAs($this->superadmin)->post(route('admin.stores.transfer-owner', $this->store), ['owner_user_id' => $replacement->id])->assertRedirect();
    expect($this->store->fresh()->owner_id)->toBe($replacement->id);
    expect($this->owner->fresh()->current_store_id)->toBe($otherStore->id);
    expect($this->store->users()->whereKey($this->owner->id)->exists())->toBeFalse();
    expect($this->store->users()->whereKey($replacement->id)->first()->pivot->role)->toBe('owner');
    expect(Product::withoutGlobalScopes()->find($product->id))->not->toBeNull();
    $this->actingAs($this->owner)->get(route('dashboard'))->assertOk();
    $this->getJson('/api/v1/sync/pull?entity=products&since=0', ['X-Store-Id' => (string) $this->store->id])->assertForbidden();
});

it('only lists active owners as ownership transfer candidates', function () {
    $archivedStore = makeStore('Toko Arsip');
    $archivedOnlyOwner = makeMember($archivedStore, 'owner');
    $activeStore = makeStore('Toko Aktif');
    $activeOwner = makeMember($activeStore, 'owner');

    $this->actingAs($this->superadmin)->post(route('admin.stores.archive', $archivedStore), ['confirmation' => 'ARSIPKAN'])->assertRedirect();
    $this->get(route('admin.stores.show', $this->store))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('eligible_owners', fn ($owners) => collect($owners)->pluck('id')->contains($activeOwner->id)
                && ! collect($owners)->pluck('id')->contains($archivedOnlyOwner->id)));
});

it('revokes only cashier membership in selected store and retains access elsewhere', function () {
    $cashier = makeMember($this->store, 'cashier');
    $otherStore = makeStore('Cabang Lain');
    $cashier->stores()->attach($otherStore->id, ['role' => 'cashier']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    $cashier->assignRole('cashier');

    $this->actingAs($this->superadmin)->post(route('admin.stores.members.revoke', [$this->store, $this->owner]))->assertStatus(422);
    $this->post(route('admin.stores.members.revoke', [$this->store, $cashier]))->assertRedirect();

    expect($this->store->users()->whereKey($cashier->id)->exists())->toBeFalse();
    expect($otherStore->users()->whereKey($cashier->id)->exists())->toBeTrue();
    $this->actingAs($cashier)->getJson('/api/v1/sync/pull?entity=products&since=0', ['X-Store-Id' => (string) $this->store->id])->assertForbidden();
    $this->getJson('/api/v1/sync/pull?entity=products&since=0', ['X-Store-Id' => (string) $otherStore->id])->assertOk();
});

it('repeated fresh-store submission reuses the same replacement and never creates duplicates', function () {
    $this->actingAs($this->superadmin)->post(route('admin.stores.archive', $this->store), ['confirmation' => 'ARSIPKAN'])->assertRedirect();
    $this->post(route('admin.stores.fresh', $this->store), ['name' => 'Cabang Baru'])->assertRedirect();
    $id = $this->store->fresh()->replacement_store_id;
    $this->post(route('admin.stores.fresh', $this->store), ['name' => 'Cabang Lain'])->assertRedirect(route('admin.stores.show', $id));
    expect(Store::query()->count())->toBe(2);
});

it('keeps archived cashier memberships for audit and restricts replacement selection to cashier', function () {
    $cashier = makeMember($this->store, 'cashier');
    $this->actingAs($this->superadmin)->post(route('admin.stores.archive', $this->store), ['confirmation' => 'ARSIPKAN'])->assertRedirect();
    $this->post(route('admin.stores.members.revoke', [$this->store, $cashier]))->assertStatus(422);
    expect($this->store->users()->whereKey($cashier->id)->exists())->toBeTrue();
    $this->post(route('admin.stores.fresh', $this->store), ['name' => 'Cabang Baru', 'member_ids' => [$this->owner->id]])->assertSessionHasErrors('member_ids.0');
    expect($this->store->fresh()->replacement_store_id)->toBeNull();
});
