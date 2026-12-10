<?php

use App\Models\OwnerSubscriptionAudit;
use App\Models\OwnerSubscriptionGrant;
use App\Models\PlatformSubscriptionSetting;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function subscriptionOwner(): array
{
    $store = makeStore('Outlet Utama');
    $owner = makeMember($store, 'owner');
    $store->update(['owner_id' => $owner->id]);
    $owner->forceFill(['onboarding_status' => 'completed'])->save();

    return [$owner, $store];
}

it('starts with Rp99,000 annual pricing and grants one free outlet only', function () {
    $this->withoutVite();
    [$owner] = subscriptionOwner();
    $superadmin = makeSuperadmin(['onboarding_status' => 'completed']);

    $this->actingAs($superadmin)->get(route('admin.subscriptions.index'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Subscriptions/Index')
            ->where('annual_price', 99000)
            ->where('annual_term_months', 12)
            ->has('owners.data', 1)
            ->where('owners.data.0.id', $owner->id)
            ->where('owners.data.0.paid_slots_active', 0)
            ->where('owners.data.0.allowed_outlets', 1));

    expect(PlatformSubscriptionSetting::current()->annual_price)->toBe(99000);
});

it('bulk loads outlet counts and grant rows for the visible owner page', function () {
    $firstStore = makeStore('Owner A Outlet');
    $firstOwner = makeMember($firstStore, 'owner');
    $firstOwner->forceFill(['name' => 'Owner A'])->save();
    $firstStore->update(['owner_id' => $firstOwner->id]);
    $secondStore = makeStore('Owner B Outlet');
    $secondOwner = makeMember($secondStore, 'owner');
    $secondOwner->forceFill(['name' => 'Owner B'])->save();
    $secondStore->update(['owner_id' => $secondOwner->id]);
    $thirdStore = makeStore('Owner C Outlet');
    $thirdOwner = makeMember($thirdStore, 'owner');
    $thirdOwner->forceFill(['name' => 'Owner C'])->save();
    $thirdStore->update(['owner_id' => $thirdOwner->id]);
    OwnerSubscriptionGrant::query()->create([
        'owner_user_id' => $firstOwner->id,
        'slots' => 2,
        'starts_at' => now()->startOfDay(),
        'ends_at' => now()->addYear()->endOfDay(),
        'status' => 'active',
        'reason' => 'Akses kuota beberapa outlet',
        'created_by_user_id' => makeSuperadmin()->id,
    ]);
    $admin = makeSuperadmin(['onboarding_status' => 'completed']);
    $this->withoutVite();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = strtolower($query->sql);
    });

    $this->actingAs($admin)->get(route('admin.subscriptions.index'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->has('owners.data', 3)
            ->where('owners.data.0.id', $firstOwner->id)
            ->where('owners.data.0.active_outlets_count', 1)
            ->where('owners.data.0.paid_slots_active', 2)
            ->where('owners.data.0.allowed_outlets', 3)
            ->where('owners.data.1.id', $secondStore->owner_id)
            ->where('owners.data.1.paid_slots_active', 0));

    expect(count(array_filter($queries, fn (string $sql) => str_contains($sql, 'owner_subscription_grants'))))->toBe(1)
        ->and(count(array_filter($queries, fn (string $sql) => str_contains($sql, 'count(*) as outlet_count'))))->toBe(1);
});

it('allows additional outlet creation only while owner has an active paid slot', function () {
    [$owner, $existingStore] = subscriptionOwner();
    Sanctum::actingAs($owner);

    $this->postJson('/api/v1/stores', ['name' => 'Cabang Kedua'])->assertForbidden();

    $admin = makeSuperadmin(['onboarding_status' => 'completed']);
    $this->actingAs($admin)->post(route('admin.subscriptions.grants.store', $owner), [
        'slots' => 1,
        'starts_at' => now()->subMinute()->toDateString(),
        'ends_at' => now()->addYear()->toDateString(),
        'reason' => 'Pemberian akses uji coba tahunan',
    ])->assertRedirect();

    Sanctum::actingAs($owner);
    $this->postJson('/api/v1/stores', ['name' => 'Cabang Kedua'])
        ->assertCreated()->assertJsonPath('store.name', 'Cabang Kedua');
    $second = Store::query()->where('owner_id', $owner->id)->where('name', 'Cabang Kedua')->firstOrFail();

    OwnerSubscriptionGrant::query()->firstOrFail()->update(['ends_at' => now()->subMinute()]);
    $this->postJson('/api/v1/stores', ['name' => 'Cabang Ketiga'])->assertForbidden();
    expect($existingStore->fresh()->archived_at)->toBeNull()
        ->and($second->fresh()->archived_at)->toBeNull()
        ->and($owner->fresh()->stores()->count())->toBe(2);
});

it('keeps entitlement active through the selected end date then expires next day', function () {
    [$owner] = subscriptionOwner();
    $admin = makeSuperadmin(['onboarding_status' => 'completed']);
    $this->withoutVite();
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));
    $this->actingAs($admin)->post(route('admin.subscriptions.grants.store', $owner), [
        'slots' => 1,
        'starts_at' => '2026-12-10',
        'ends_at' => '2026-12-11',
        'reason' => 'Akses cabang sampai tanggal sebelas',
    ])->assertRedirect();

    $grant = OwnerSubscriptionGrant::query()->firstOrFail();
    expect($grant->ends_at->format('Y-m-d H:i:s'))->toBe('2026-12-11 23:59:59');
    Carbon::setTestNow(Carbon::parse('2026-12-11 23:59:59'));
    expect(app(\App\Support\OwnerOutletEntitlements::class)->activePaidSlots($owner))->toBe(1);
    $this->actingAs($admin)->get(route('admin.subscriptions.index'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->where('owners.data.0.paid_slots_active', 1)
            ->where('owners.data.0.grants.0.status', 'active')
            ->where('owners.data.0.grants.0.active_slots', 1));
    Carbon::setTestNow(Carbon::parse('2026-12-12 00:00:00'));
    expect(app(\App\Support\OwnerOutletEntitlements::class)->activePaidSlots($owner))->toBe(0);
    $this->get(route('admin.subscriptions.index'))
        ->assertOk()->assertInertia(fn ($page) => $page
            ->where('owners.data.0.paid_slots_active', 0)
            ->where('owners.data.0.grants.0.status', 'expired')
            ->where('owners.data.0.grants.0.active_slots', 0));
    Carbon::setTestNow();
});

it('supports grant adjustment and revocation with append-only actor audit', function () {
    [$owner] = subscriptionOwner();
    $admin = makeSuperadmin(['onboarding_status' => 'completed']);
    $this->actingAs($admin);

    $this->put(route('admin.subscriptions.price'), [
        'annual_price' => 125000,
        'reason' => 'Penyesuaian harga paket tahunan',
    ])->assertRedirect();
    expect(PlatformSubscriptionSetting::current()->annual_price)->toBe(125000);

    $this->post(route('admin.subscriptions.grants.store', $owner), [
        'slots' => 2,
        'starts_at' => now()->toDateString(),
        'ends_at' => now()->addYear()->toDateString(),
        'reason' => 'Dukungan pembukaan beberapa cabang',
    ])->assertRedirect();
    $grant = OwnerSubscriptionGrant::query()->firstOrFail();

    $this->patch(route('admin.subscriptions.grants.update', $grant), [
        'slots' => 3,
        'reason' => 'Penambahan kuota menjadi tiga slot',
    ])->assertRedirect();
    expect($grant->fresh()->slots)->toBe(3);

    $this->post(route('admin.subscriptions.grants.revoke', $grant), [
        'reason' => 'Permintaan pemilik menghentikan fasilitas',
    ])->assertRedirect();
    expect($grant->fresh()->status)->toBe('revoked')
        ->and(OwnerSubscriptionAudit::query()->count())->toBe(4)
        ->and(OwnerSubscriptionAudit::query()->where('actor_user_id', $admin->id)->count())->toBe(4)
        ->and(OwnerSubscriptionAudit::query()->where('action', 'grant_revoked')->firstOrFail()->before_state['slots'])->toBe(3);

    $audit = OwnerSubscriptionAudit::query()->firstOrFail();
    expect(fn () => $audit->delete())->toThrow(LogicException::class);
});

it('rejects grants for non-owner accounts and invalid date or price values', function () {
    [$owner] = subscriptionOwner();
    $cashier = User::factory()->create();
    $admin = makeSuperadmin(['onboarding_status' => 'completed']);
    $this->actingAs($admin);

    $this->post(route('admin.subscriptions.grants.store', $cashier), [
        'slots' => 1, 'starts_at' => now()->toDateString(), 'ends_at' => now()->addYear()->toDateString(),
        'reason' => 'Akun ini bukan owner toko',
    ])->assertStatus(422);

    $this->post(route('admin.subscriptions.grants.store', $owner), [
        'slots' => 1, 'starts_at' => now()->toDateString(), 'ends_at' => now()->subDay()->toDateString(),
        'reason' => 'Rentang tanggal invalid',
    ])->assertSessionHasErrors('ends_at');

    $this->put(route('admin.subscriptions.price'), [
        'annual_price' => 0, 'reason' => 'Harga tidak valid',
    ])->assertSessionHasErrors('annual_price');

    expect(OwnerSubscriptionGrant::query()->count())->toBe(0)
        ->and(OwnerSubscriptionAudit::query()->count())->toBe(0);
});

it('does not let an owner use another owner’s grant', function () {
    [$firstOwner] = subscriptionOwner();
    [$secondOwner] = subscriptionOwner();
    $admin = makeSuperadmin(['onboarding_status' => 'completed']);
    $this->actingAs($admin)->post(route('admin.subscriptions.grants.store', $firstOwner), [
        'slots' => 2, 'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addYear()->toDateString(),
        'reason' => 'Kuota hanya untuk akun pemilik pertama',
    ])->assertRedirect();

    Sanctum::actingAs($secondOwner);
    $this->postJson('/api/v1/stores', ['name' => 'Cabang Tanpa Hak'])->assertForbidden();
    expect($secondOwner->fresh()->stores()->count())->toBe(1);
});
