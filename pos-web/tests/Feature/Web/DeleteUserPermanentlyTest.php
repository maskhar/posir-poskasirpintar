<?php

use App\Models\Store;
use App\Models\User;
use App\Models\UserLifecyclePurge;
use App\Models\OwnerSubscriptionAudit;
use App\Models\OwnerSubscriptionGrant;
use App\Actions\Admin\DeleteUserPermanently;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function userDeletionPayload(User $user, User $admin, string $password = 'admin-password-123456'): array
{
    return [
        'confirmation_email' => $user->email,
        'confirmation_phrase' => "HAPUS {$user->id}",
        'impact_fingerprint' => app(DeleteUserPermanently::class)->impact($user, $admin)['impact_fingerprint'],
        'password' => $password,
        'reason' => 'Permintaan pemilik platform untuk menghapus akun',
        'backup_reference' => 'backup-tested-2026-12-04',
        'acknowledge_irreversible' => true,
    ];
}

beforeEach(function () {
    config(['store_lifecycle.destructive_enabled' => true]);
    Storage::fake('public');
    Storage::fake('local');
});

it('deletes a detached user, frees their email for a fresh Owner registration, and leaves other accounts intact', function () {
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $target = User::factory()->create();
    $other = User::factory()->create();
    $target->createToken('pos-phone');
    Storage::disk('local')->put("member-avatars/users/{$target->id}/photo.jpg", 'private');

    $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $target))
        ->assertOk()->assertJsonPath('storage_files', 1)->assertJsonPath('owned_stores_count', 0);
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $target), userDeletionPayload($target, $admin))
        ->assertRedirect(route('admin.users.index'))->assertSessionHas('success');

    expect(User::find($target->id))->toBeNull()
        ->and($other->fresh())->not->toBeNull()
        ->and(Storage::disk('local')->exists("member-avatars/users/{$target->id}/photo.jpg"))->toBeFalse()
        ->and(UserLifecyclePurge::query()->latest()->first()->status)->toBe('complete');

    config(['platform.public_registration' => true]);
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Akun Owner Baru',
        'email' => $target->email,
        'password' => 'password-baru-123',
    ])->assertCreated()->assertJsonPath('user.onboarding_status', 'pending');

    expect(User::query()->where('email', $target->email)->count())->toBe(1);
});

it('permanently removes cashier attendance snapshots and only that user selfie files from shared outlet', function () {
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $owner->id]);
    $target = User::factory()->create(['current_store_id' => $store->id]);
    $otherCashier = User::factory()->create(['current_store_id' => $store->id]);
    $target->stores()->attach($store->id, ['role' => 'cashier']);
    $otherCashier->stores()->attach($store->id, ['role' => 'cashier']);
    $targetAttendance = (string) \Illuminate\Support\Str::uuid();
    $otherAttendance = (string) \Illuminate\Support\Str::uuid();
    $targetPhoto = "attendance/stores/{$store->id}/{$targetAttendance}/checkin.jpg";
    $otherPhoto = "attendance/stores/{$store->id}/{$otherAttendance}/checkin.jpg";
    foreach ([[$targetAttendance, $target, $targetPhoto], [$otherAttendance, $otherCashier, $otherPhoto]] as [$id, $user, $photo]) {
        DB::table('attendance_records')->insert([
            'id' => $id, 'store_id' => $store->id, 'user_id' => $user->id,
            'employee_name_snapshot' => $user->name, 'role_snapshot' => 'cashier',
            'work_date' => '2026-12-16', 'check_in_at' => ms(),
            'check_in_verification_status' => 'verified', 'check_in_photo_path' => $photo,
            'check_in_photo_sha256' => hash('sha256', $id), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Storage::disk('local')->put($photo, 'private-selfie');
    }

    $preview = $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $target))
        ->assertOk()->assertJsonPath('attendance_records', 1)->assertJsonPath('attendance_selfie_files', 1)->json();
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $target), [
        ...userDeletionPayload($target, $admin), 'impact_fingerprint' => $preview['impact_fingerprint'],
    ])->assertRedirect(route('admin.users.index'))->assertSessionHas('success');

    expect(DB::table('attendance_records')->where('id', $targetAttendance)->exists())->toBeFalse()
        ->and(DB::table('attendance_records')->where('id', $otherAttendance)->exists())->toBeTrue()
        ->and(Storage::disk('local')->exists($targetPhoto))->toBeFalse()
        ->and(Storage::disk('local')->exists($otherPhoto))->toBeTrue();
});

it('deletes owned stores and exclusive cashiers but preserves shared cashier and their other store', function () {
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();
    $ownedStore = Store::factory()->create(['owner_id' => $owner->id]);
    $otherStore = Store::factory()->create(['owner_id' => $otherOwner->id]);
    $exclusive = User::factory()->create(['current_store_id' => $ownedStore->id]);
    $shared = User::factory()->create(['current_store_id' => $ownedStore->id]);
    $exclusive->stores()->attach($ownedStore->id, ['role' => 'cashier']);
    $shared->stores()->attach($ownedStore->id, ['role' => 'cashier']);
    $shared->stores()->attach($otherStore->id, ['role' => 'cashier']);
    Storage::disk('public')->put("media/stores/{$ownedStore->id}/photo.jpg", 'product');
    Storage::disk('public')->put("media/stores/{$otherStore->id}/keep.jpg", 'other merchant');

    $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $owner))
        ->assertOk()->assertJsonPath('owned_stores_count', 1)->assertJsonCount(1, 'shared_members');
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), userDeletionPayload($owner, $admin))
        ->assertRedirect(route('admin.users.index'))->assertSessionHas('success');

    expect(Store::find($ownedStore->id))->toBeNull()
        ->and(User::find($owner->id))->toBeNull()
        ->and(User::find($exclusive->id))->toBeNull()
        ->and($otherStore->fresh())->not->toBeNull()
        ->and($shared->fresh()->current_store_id)->toBe($otherStore->id)
        ->and(Storage::disk('public')->exists("media/stores/{$ownedStore->id}/photo.jpg"))->toBeFalse()
        ->and(Storage::disk('public')->exists("media/stores/{$otherStore->id}/keep.jpg"))->toBeTrue();
});

it('purges owner subscription grants and anonymizes actor identity in surviving audits on permanent deletion', function () {
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $owner = User::factory()->create();
    $otherOwner = User::factory()->create();
    Store::factory()->create(['owner_id' => $owner->id]);
    Store::factory()->create(['owner_id' => $otherOwner->id]);
    $grant = OwnerSubscriptionGrant::query()->create([
        'owner_user_id' => $owner->id, 'slots' => 2,
        'starts_at' => now()->startOfDay(), 'ends_at' => now()->addYear()->endOfDay(),
        'status' => 'active', 'reason' => 'Grant milik owner yang akan dihapus', 'created_by_user_id' => $admin->id,
    ]);
    $survivingGrant = OwnerSubscriptionGrant::query()->create([
        'owner_user_id' => $otherOwner->id, 'slots' => 1,
        'starts_at' => now()->startOfDay(), 'ends_at' => now()->addYear()->endOfDay(),
        'status' => 'active', 'reason' => 'Grant owner yang tetap ada', 'created_by_user_id' => $admin->id,
    ]);
    OwnerSubscriptionAudit::query()->create([
        'actor_user_id' => $owner->id, 'owner_user_id' => $owner->id, 'grant_id' => $grant->id,
        'action' => 'grant_created', 'after_state' => ['slots' => 2], 'reason' => 'Audit terikat pada owner yang dihapus',
        'occurred_at' => now(),
    ]);
    $survivingAudit = OwnerSubscriptionAudit::query()->create([
        'actor_user_id' => $owner->id, 'owner_user_id' => $otherOwner->id, 'grant_id' => $survivingGrant->id,
        'action' => 'grant_updated', 'before_state' => ['slots' => 1], 'after_state' => ['slots' => 2],
        'reason' => 'Audit owner lain dengan actor yang dihapus', 'occurred_at' => now(),
    ]);

    $preview = app(DeleteUserPermanently::class)->impact($owner, $admin);
    expect($preview['table_counts']['owner_subscription_grants'])->toBe(1)
        ->and($preview['table_counts']['owner_subscription_audits'])->toBe(2);

    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), userDeletionPayload($owner, $admin, 'admin-password-123456'))
        ->assertRedirect(route('admin.users.index'))->assertSessionHas('success');

    expect(OwnerSubscriptionGrant::query()->where('owner_user_id', $owner->id)->exists())->toBeFalse()
        ->and($survivingGrant->fresh())->not->toBeNull()
        ->and(OwnerSubscriptionAudit::query()->where('owner_user_id', $owner->id)->exists())->toBeFalse()
        ->and($survivingAudit->fresh()->actor_user_id)->toBeNull();
});

it('rejects superadmin deletion, wrong password and disabled deletion flag', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $otherAdmin = makeSuperadmin();
    $user = User::factory()->create();

    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $admin), userDeletionPayload($admin, $admin))
        ->assertStatus(422);
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $otherAdmin), userDeletionPayload($otherAdmin, $admin))
        ->assertStatus(422);
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $user), userDeletionPayload($user, $admin, 'wrong'))
        ->assertSessionHasErrors('password');
    config(['store_lifecycle.destructive_enabled' => false]);
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $user), userDeletionPayload($user, $admin))
        ->assertStatus(503);
    expect($user->fresh())->not->toBeNull();
});

it('refuses stale deletion preview when new exclusive cashier, owned store, or shared membership appears', function (string $change) {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $owner->id]);
    $payload = userDeletionPayload($owner, $admin);
    $addedUser = null;
    $addedStore = null;

    if ($change === 'new cashier') {
        $addedUser = User::factory()->create();
        $addedUser->stores()->attach($store->id, ['role' => 'cashier']);
    } elseif ($change === 'new store') {
        $addedStore = Store::factory()->create(['owner_id' => $owner->id]);
    } elseif ($change === 'shared membership') {
        $addedUser = User::factory()->create();
        $otherOwner = User::factory()->create();
        $otherStore = Store::factory()->create(['owner_id' => $otherOwner->id]);
        $addedUser->stores()->attach($otherStore->id, ['role' => 'cashier']);
        $addedUser->stores()->attach($store->id, ['role' => 'cashier']);
    } elseif ($change === 'new tenant row') {
        DB::table('products')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'store_id' => $store->id,
            'name' => 'Produk baru sesudah preview', 'price' => 2500, 'cost' => 0,
            'track_stock' => 0, 'stock' => 0, 'active' => 1,
            'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
        ]);
    } elseif ($change === 'new storage file') {
        Storage::disk('public')->put("media/stores/{$store->id}/added-after-preview.png", 'new image');
    }

    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), $payload)
        ->assertSessionHasErrors('impact_fingerprint');
    expect($owner->fresh())->not->toBeNull()
        ->and($store->fresh())->not->toBeNull()
        ->and(UserLifecyclePurge::query()->count())->toBe(0);
    if ($addedUser) {
        expect($addedUser->fresh())->not->toBeNull();
    }
    if ($addedStore) {
        expect($addedStore->fresh())->not->toBeNull();
    }
    if ($change === 'new tenant row') {
        expect(DB::table('products')->where('store_id', $store->id)->count())->toBe(1);
    }
    if ($change === 'new storage file') {
        expect(Storage::disk('public')->exists("media/stores/{$store->id}/added-after-preview.png"))->toBeTrue();
    }

    // Superadmin sees the changed scope and explicitly confirms the new preview.
    $fresh = $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $owner))
        ->assertOk()->json('impact_fingerprint');
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), [
        ...$payload, 'impact_fingerprint' => $fresh,
    ])->assertRedirect(route('admin.users.index'))->assertSessionHas('success');
    expect($owner->fresh())->toBeNull();
})->with(['new cashier', 'new store', 'shared membership', 'new tenant row', 'new storage file']);

it('rejects stale preview when one product becomes a category but displayed total remains one', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $owner->id]);
    $productId = (string) \Illuminate\Support\Str::uuid();
    DB::table('products')->insert([
        'id' => $productId, 'store_id' => $store->id, 'name' => 'Produk lama',
        'price' => 2500, 'cost' => 0, 'track_stock' => 0, 'stock' => 0,
        'active' => 1, 'created_at' => 1, 'updated_at' => 1,
        'sync_version' => 0,
    ]);
    $preview = $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $owner))
        ->assertOk()->assertJsonPath('business_rows', 1)->json();
    $payload = [
        ...userDeletionPayload($owner, $admin),
        'impact_fingerprint' => $preview['impact_fingerprint'],
    ];

    DB::table('products')->where('id', $productId)->delete();
    DB::table('categories')->insert([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'store_id' => $store->id,
        'name' => 'Kategori baru', 'created_at' => 1, 'updated_at' => 1,
        'sync_version' => 0,
    ]);

    $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $owner))
        ->assertOk()->assertJsonPath('business_rows', 1);
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), $payload)
        ->assertSessionHasErrors('impact_fingerprint');
    expect($owner->fresh())->not->toBeNull()
        ->and($store->fresh())->not->toBeNull()
        ->and(DB::table('categories')->where('store_id', $store->id)->count())->toBe(1)
        ->and(UserLifecyclePurge::query()->count())->toBe(0);

    $freshFingerprint = $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $owner))
        ->assertOk()->json('impact_fingerprint');
    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), [
        ...$payload, 'impact_fingerprint' => $freshFingerprint,
    ])->assertRedirect(route('admin.users.index'))->assertSessionHas('success');
});

it('includes refund and modifier rows in permanent deletion impact and fingerprint', function () {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $admin = makeSuperadmin();
    $admin->forceFill(['password' => 'admin-password-123456'])->save();
    $owner = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $owner->id]);
    $owner->stores()->attach($store->id, ['role' => 'owner']);
    $product = (string) \Illuminate\Support\Str::uuid();
    $group = (string) \Illuminate\Support\Str::uuid();
    $option = (string) \Illuminate\Support\Str::uuid();
    $mapping = (string) \Illuminate\Support\Str::uuid();
    $sale = (string) \Illuminate\Support\Str::uuid();
    $cashflow = (string) \Illuminate\Support\Str::uuid();
    DB::table('products')->insert([
        'id' => $product, 'store_id' => $store->id, 'name' => 'Produk',
        'price' => 2000, 'cost' => 0, 'track_stock' => 0, 'stock' => 0,
        'active' => 1, 'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('modifier_groups')->insert([
        'id' => $group, 'store_id' => $store->id, 'name' => 'Level', 'active' => 1,
        'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('modifier_options')->insert([
        'id' => $option, 'store_id' => $store->id, 'group_id' => $group, 'name' => 'Pedas',
        'price_delta' => 0, 'active' => 1, 'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('product_modifier_groups')->insert([
        'id' => $mapping, 'store_id' => $store->id, 'product_id' => $product,
        'modifier_group_id' => $group, 'required' => 0, 'min_select' => 0, 'max_select' => 1,
        'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('sales')->insert([
        'id' => $sale, 'store_id' => $store->id, 'number' => 'S-1', 'subtotal' => 2000,
        'total' => 2000, 'paid' => 2000, 'change_due' => 0, 'payment_method' => 'cash',
        'status' => 'completed', 'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('cashflow_entries')->insert([
        'id' => $cashflow, 'store_id' => $store->id, 'direction' => 'credit', 'amount' => 500,
        'source' => 'sale', 'source_ref' => $sale, 'occurred_at' => 1,
        'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('sale_refunds')->insert([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'store_id' => $store->id,
        'sale_id' => $sale, 'cashflow_entry_id' => $cashflow, 'amount' => 500,
        'method' => 'cash', 'reason' => 'Retur', 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
        'actor_name_snapshot' => 'Kasir', 'actor_email_snapshot' => 'cashier@example.test',
        'stock_restored' => 0, 'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('legacy_sync_previews')->insert([
        'id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $owner->id,
        'store_id' => $store->id, 'device_id' => 'device-1', 'snapshot_id' => (string) \Illuminate\Support\Str::uuid(),
        'batch_index' => 0, 'batch_count' => 1, 'snapshot_entities' => '{}', 'batch_entities' => '{}',
        'source' => '{}', 'provenance' => 'owner_attested', 'owner_attested' => 1,
        'payload_hash' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(5),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $preview = $this->actingAs($admin)->getJson(route('admin.users.deletion-impact', $owner))
        ->assertOk()->assertJsonPath('table_counts.sale_refunds', 1)->json();
    expect($preview['table_counts']['sale_refunds'])->toBe(1)
        ->and($preview['table_counts']['modifier_groups'])->toBe(1)
        ->and($preview['table_counts']['modifier_options'])->toBe(1)
        ->and($preview['table_counts']['product_modifier_groups'])->toBe(1)
        ->and($preview['table_counts']['legacy_sync_previews'])->toBe(1)
        ->and($preview['table_counts']['store_user'])->toBe(1);
    expect($preview['business_rows'])->toBe(9);

    $payload = [...userDeletionPayload($owner, $admin), 'impact_fingerprint' => $preview['impact_fingerprint']];
    DB::table('sale_refunds')->delete();
    DB::table('modifier_options')->delete();

    $this->actingAs($admin)->delete(route('admin.users.delete-permanent', $owner), $payload)
        ->assertSessionHasErrors('impact_fingerprint');
    expect($owner->fresh())->not->toBeNull()
        ->and($store->fresh())->not->toBeNull();
});
