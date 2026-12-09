<?php

use App\Models\BusinessProfile;
use App\Models\Store;
use App\Models\User;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    seedRoles();
    config(['platform.public_registration' => true]);
});

function webPendingOwner(): User
{
    return User::factory()->create(['onboarding_status' => 'pending', 'current_store_id' => null]);
}

it('shows saved setup on web and rejects store dashboard until completion', function () {
    $user = webPendingOwner();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('onboarding.show'));
    $this->actingAs($user)->get(route('onboarding.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Onboarding/Setup')
            ->where('onboarding.status', 'pending'));

    $this->actingAs($user)->put(route('onboarding.save'), [
        'owner_name' => 'Ani Pemilik', 'business_name' => 'Kopi Ani',
    ])->assertRedirect();

    expect($user->fresh()->onboarding_data['business_name'])->toBe('Kopi Ani');

    $this->actingAs($user)->get(route('onboarding.show'))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Onboarding/Setup')->where('onboarding.draft.business_name', 'Kopi Ani'));

    $this->actingAs($user)->post(route('logout'));
    $this->post(route('login'), [
        'email' => $user->email, 'password' => 'password',
    ])->assertRedirect(route('onboarding.show'));
});

it('finishes setup once and protects onboarding from repeat changes', function () {
    $user = webPendingOwner();

    $this->actingAs($user)->put(route('onboarding.save'), [
        'owner_name' => 'Ani', 'owner_phone' => '0812345678',
        'business_name' => 'Kopi Ani', 'business_type' => 'cafe',
        'store_name' => 'Kopi Ani Kemang', 'store_address' => 'Jalan Kemang 10',
    ])->assertRedirect();

    $this->actingAs($user)->post(route('onboarding.complete'))->assertRedirect(route('stores.select'));

    $user->refresh();
    expect($user->onboarding_status)->toBe('completed')
        ->and($user->name)->toBe('Ani')
        ->and($user->stores()->count())->toBe(1)
        ->and(BusinessProfile::where('owner_id', $user->id)->count())->toBe(1)
        ->and(Store::where('owner_id', $user->id)->count())->toBe(1);

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('stores.select'));
    $this->actingAs($user)->post(route('stores.select.confirm', $user->stores()->first()))->assertRedirect(route('dashboard'));
    $this->actingAs($user)->get(route('dashboard'))->assertOk();
    $this->actingAs($user)->get(route('onboarding.show'))->assertRedirect(route('stores.select'));
    $this->actingAs($user)->put(route('onboarding.save'), ['store_name' => 'Other'])->assertForbidden();
    $this->actingAs($user)->post(route('onboarding.complete'))->assertForbidden();
    expect(Store::where('owner_id', $user->id)->count())->toBe(1);
});

it('does not accept public setup for a completed staff account', function () {
    $store = makeStore();
    $cashier = makeMember($store, 'cashier');

    $this->actingAs($cashier)->get(route('onboarding.show'))->assertRedirect(route('stores.select'));
    $this->actingAs($cashier)->put(route('onboarding.save'), [
        'store_name' => 'Hijack', 'owner_name' => 'Hijack',
    ])->assertForbidden();
    expect(Store::where('owner_id', $cashier->id)->count())->toBe(0);
});
