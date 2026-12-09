<?php

use App\Models\Store;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

it('groups cashiers below owner and their store including archived stores', function () {
    $admin = makeSuperadmin();
    $owner = User::factory()->create(['name' => 'Pemilik Pagi']);
    $active = Store::factory()->create(['owner_id' => $owner->id, 'name' => 'Cabang Pagi']);
    $archived = Store::factory()->create(['owner_id' => $owner->id, 'name' => 'Cabang Lama', 'archived_at' => now()]);
    $cashier = User::factory()->create(['name' => 'Kasir Satu']);
    $cashier->stores()->attach($archived->id, ['role' => 'cashier']);
    $other = User::factory()->create(['name' => 'Tanpa Toko']);

    foreach (['Pemilik Pagi', 'Cabang Pagi', 'Cabang Lama', 'Kasir Satu'] as $query) {
        $this->actingAs($admin)->get(route('admin.users.index', ['q' => $query]))
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->has('owners.data', 1)
                ->where('owners.data.0.owner.id', $owner->id)
                ->has('owners.data.0.stores', 2)
                ->where('owners.data.0.stores.0.archived_at', $archived->archived_at->toIso8601String())
                ->where('owners.data.0.stores.0.cashiers.0.id', $cashier->id));
    }

    $this->actingAs($admin)->get(route('admin.users.index', ['q' => 'Tanpa Toko']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('owners.data', 0)
            ->where('other_users.data.0.id', $other->id));
});

it('exposes every unattached account through separate pagination after first hundred', function () {
    $admin = makeSuperadmin();
    foreach (range(1, 105) as $number) {
        User::factory()->create(['name' => 'Tanpa Toko '.$number]);
    }

    $this->actingAs($admin)->get(route('admin.users.index', ['q' => 'Tanpa Toko']))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('other_users.data', 20)
            ->where('other_users.total', 105));

    $this->actingAs($admin)->get(route('admin.users.index', ['q' => 'Tanpa Toko', 'other_users_page' => 6]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('other_users.data', 5)
            ->where('other_users.current_page', 6)
            ->where('owners.current_page', 1));
});

it('paginates owners without detaching their full store and cashier hierarchy', function () {
    $admin = makeSuperadmin();
    foreach (range(1, 22) as $number) {
        $owner = User::factory()->create();
        Store::factory()->create(['owner_id' => $owner->id]);
    }

    $this->actingAs($admin)->get(route('admin.users.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('owners.data', 20)
            ->where('owners.total', 22));

    $this->actingAs($admin)->get(route('admin.users.index', ['owners_page' => 2]))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('owners.data', 2)
            ->where('owners.current_page', 2));
});
