<?php

use App\Actions\Admin\SetSuperadmin;
use App\Models\Donation;
use App\Models\OwnerSubscriptionGrant;
use App\Models\PlatformAdminActivity;
use App\Models\Store;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->store = makeStore('Toko A');
    $this->owner = makeMember($this->store, 'owner');
});

it('keeps ordinary users out of the platform area', function () {
    $this->actingAs($this->owner)->get(route('admin.dashboard'))->assertForbidden();
    $this->actingAs($this->owner)->get(route('admin.stores.index'))->assertForbidden();
    $this->actingAs($this->owner)->get(route('admin.stores.report', $this->store))->assertForbidden();
    $this->actingAs($this->owner)->get(route('admin.stores.export', $this->store))->assertForbidden();
    $this->actingAs($this->owner)->get(route('admin.users.index'))->assertForbidden();
    $this->actingAs($this->owner)->get(route('admin.donations.index'))->assertForbidden();
});

// Terpisah: actingAs() bertahan seumur test, jadi cek tamu tidak bisa menumpang
// test di atas — user-nya masih login dan hasilnya 403, bukan redirect.
it('sends a guest to the login page', function () {
    $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
});

it('shows platform-wide numbers to a superadmin', function () {
    webProduct($this->store, $this->owner);
    $superadmin = makeSuperadmin();

    $this->actingAs($superadmin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Dashboard')
            ->where('app.web_version', '0.6.0')
            ->where('kpi.products', 1)
            ->where('kpi.stores', 1)
            ->has('ops_health.components', 3)
            ->where('subscription_summary.active_outlets', 1)
            ->has('followups.pending_onboarding')
            ->has('recent_activity')
            ->has('growth.months', 12)
            ->has('revenue.values', 12));
});

it('shows actionable onboarding counts and recent superadmin activity', function () {
    $pending = User::factory()->create(['onboarding_status' => 'pending']);
    $orphan = User::factory()->create(['onboarding_status' => 'completed']);
    $superadmin = makeSuperadmin();

    PlatformAdminActivity::query()->create([
        'actor_user_id' => $superadmin->id,
        'activity_type' => 'mutation',
        'route_name' => 'admin.stores.archive',
        'http_method' => 'POST',
        'subject_type' => 'store',
        'subject_id' => (string) $this->store->id,
        'response_status' => 302,
        'occurred_at' => now(),
    ]);

    $this->actingAs($superadmin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('followups.pending_onboarding', 1)
            ->where('followups.accounts_without_outlet', 1)
            ->where('recent_activity.0.action', 'store_archived')
            ->where('recent_activity.0.actor', $superadmin->name)
            ->where('recent_activity.0.subject', 'Outlet #'.$this->store->id)
            ->where('recent_activity.0.status', 'completed'));
});

it('summarizes active, expiring and expired manual outlet grants accurately', function () {
    $superadmin = makeSuperadmin();
    Store::factory()->create(['archived_at' => now()]);

    OwnerSubscriptionGrant::query()->create([
        'owner_user_id' => $this->owner->id,
        'slots' => 2,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDays(10),
        'status' => 'active',
        'reason' => 'Test dashboard summary',
        'created_by_user_id' => $superadmin->id,
    ]);
    OwnerSubscriptionGrant::query()->create([
        'owner_user_id' => $this->owner->id,
        'slots' => 1,
        'starts_at' => now()->subMonths(2),
        'ends_at' => now()->subDay(),
        'status' => 'active',
        'reason' => 'Expired test grant',
        'created_by_user_id' => $superadmin->id,
    ]);

    $this->actingAs($superadmin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('subscription_summary.annual_price', 99000)
            ->where('subscription_summary.active_outlets', 1)
            ->where('subscription_summary.archived_outlets', 1)
            ->where('subscription_summary.active_grants', 1)
            ->where('subscription_summary.expiring_grants', 1)
            ->where('subscription_summary.expired_grants', 1)
            ->where('subscription_summary.granted_slots', 2));
});

it('serves report details only for the route-bound store in the superadmin area', function () {
    $superadmin = makeSuperadmin();

    $this->actingAs($superadmin)
        ->getJson(route('admin.stores.report', $this->store))
        ->assertOk()
        ->assertJsonPath('store.id', $this->store->id)
        ->assertJsonPath('store.name', $this->store->name);
});

it('lists stores across tenants without an active store context', function () {
    $storeB = makeStore('Toko B');
    $superadmin = makeSuperadmin();

    $this->actingAs($superadmin)
        ->get(route('admin.stores.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Stores/Index')
            ->has('stores.data', 2));

    $this->actingAs($superadmin)
        ->get(route('admin.stores.show', $storeB))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Stores/Show')
            ->where('store.name', 'Toko B'));
});

it('promotes and demotes a superadmin', function () {
    $superadmin = makeSuperadmin();
    $target = User::factory()->create();

    $this->actingAs($superadmin)
        ->post(route('admin.users.superadmin', $target))
        ->assertRedirect();

    expect($target->fresh()->isSuperadmin())->toBeTrue();

    $this->actingAs($superadmin)
        ->post(route('admin.users.superadmin', $target))
        ->assertRedirect();

    expect($target->fresh()->isSuperadmin())->toBeFalse();
});

it('refuses to demote yourself', function () {
    $superadmin = makeSuperadmin();

    $this->actingAs($superadmin)
        ->post(route('admin.users.superadmin', $superadmin))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect($superadmin->fresh()->isSuperadmin())->toBeTrue();
});

it('refuses to revoke the last active platform role even through the shared action', function () {
    $admin = makeSuperadmin();

    expect(fn () => app(SetSuperadmin::class)->revoke($admin))
        ->toThrow(ValidationException::class);

    expect($admin->fresh()->isSuperadmin())->toBeTrue();

    $second = makeSuperadmin();
    app(SetSuperadmin::class)->revoke($second);
    expect($second->fresh()->isSuperadmin())->toBeFalse();
    expect($admin->fresh()->isSuperadmin())->toBeTrue();
});

it('filters donations and keeps totals in step with the table', function () {
    $superadmin = makeSuperadmin();

    Donation::create([
        'order_id' => 'DON-1', 'donor_name' => 'Ani', 'amount' => 50000,
        'channel' => 'transfer', 'status' => 'approved',
    ]);
    Donation::create([
        'order_id' => 'DON-2', 'donor_name' => 'Budi', 'amount' => 25000,
        'channel' => 'saweria', 'status' => 'pending',
    ]);

    $this->actingAs($superadmin)
        ->get(route('admin.donations.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Donations/Index')
            ->has('donations.data', 2)
            ->where('totals.amount', 50000)   // yang belum ditinjau belum ikut terkumpul
            ->where('totals.pending', 1));

    $this->actingAs($superadmin)
        ->get(route('admin.donations.index', ['channel' => 'transfer']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('donations.data', 1)
            ->where('totals.count', 1));
});

it('lets a superadmin approve a donation and records who did it', function () {
    $superadmin = makeSuperadmin();
    $donation = Donation::create([
        'order_id' => 'DON-3', 'donor_name' => 'Ani', 'amount' => 50000,
        'channel' => 'transfer', 'status' => 'pending',
    ]);

    $this->actingAs($superadmin)
        ->put(route('admin.donations.update', $donation), ['status' => 'approved'])
        ->assertRedirect();

    $donation->refresh();

    expect($donation->status)->toBe('approved')
        ->and($donation->reviewed_at)->not->toBeNull()
        ->and($donation->reviewed_by)->toBe($superadmin->id);
});

it('keeps a rejected donation off the public wall', function () {
    $superadmin = makeSuperadmin();
    $donation = Donation::create([
        'order_id' => 'DON-5', 'donor_name' => 'Spam', 'amount' => 50000,
        'channel' => 'transfer', 'status' => 'pending', 'message' => 'beli followers murah',
    ]);

    $this->actingAs($superadmin)
        ->put(route('admin.donations.update', $donation), ['status' => 'rejected'])
        ->assertRedirect();

    $this->get(route('donate.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('wall', 0)->where('supporters', 0));
});

it('exports the filtered donation list as csv', function () {
    $superadmin = makeSuperadmin();
    Donation::create([
        'order_id' => 'DON-4', 'donor_name' => 'Ani', 'amount' => 50000,
        'channel' => 'transfer', 'status' => 'approved',
    ]);

    $response = $this->actingAs($superadmin)
        ->get(route('admin.donations.export'))
        ->assertOk();

    $csv = $response->streamedContent();

    expect($csv)->toContain('DON-4')->toContain('Ani');
    expect(PlatformAdminActivity::query()
        ->where('route_name', 'admin.donations.export')
        ->where('activity_type', 'sensitive_read')
        ->count())->toBe(1);
});

/*
 * Log sync dibaca langsung dari origin_device + updated_at pada row entity,
 * bukan dari tabel audit terpisah — jadi yang diuji di sini adalah bahwa
 * tulisan dari web benar-benar meninggalkan jejak yang bisa dibaca.
 */
it('shows which device wrote last in the sync log', function () {
    webProduct($this->store, $this->owner);
    $superadmin = makeSuperadmin();

    $this->actingAs($superadmin)
        ->get(route('admin.sync.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Admin/Sync')
            ->where('totals.web_devices', 1)
            ->where('devices.0.device', 'web:'.$this->owner->id)
            ->where('devices.0.store', 'Toko A')
            ->where('devices.0.is_web', true)
            ->where('devices.0.label', $this->owner->name.' (web)'));
});
