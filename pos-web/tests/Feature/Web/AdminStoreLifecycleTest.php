<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\StoreLifecyclePurge;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    config()->set('store_lifecycle.destructive_enabled', true);
    Storage::fake('public');
    Storage::fake('local');

    $this->owner = User::factory()->create();
    $this->store = Store::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Toko Aman']);
    seedRoles();
    $this->owner->stores()->attach($this->store->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    $this->owner->assignRole('owner');
    $this->owner->forceFill(['current_store_id' => $this->store->id])->save();
    $this->superadmin = makeSuperadmin();
});

function lifecyclePayload(Store $store, string $action): array
{
    $verb = $action === 'hard-reset' ? 'RESET' : 'HAPUS';

    return [
        'confirmation_name' => $store->name,
        'confirmation_phrase' => "{$verb} {$store->id}",
        'password' => 'password',
        'reason' => 'Permintaan resmi dari pemilik toko.',
        'backup_reference' => 'backup-verified-20261204',
        'acknowledge_irreversible' => '1',
    ];
}

function lifecycleEvidence(Store $store, User $uploader, string $path): string
{
    $id = (string) Str::uuid();
    DB::table('sale_payment_evidence')->insert([
        'id' => $id,
        'store_id' => $store->id,
        'sale_id' => (string) Str::uuid(),
        'uploaded_by_user_id' => $uploader->id,
        'origin_device' => 'device-test',
        'idempotency_key' => (string) Str::uuid(),
        'payment_method' => 'qris',
        'amount' => 1000,
        'file_path' => $path,
        'mime_type' => 'image/png',
        'bytes' => 4,
        'sha256' => hash('sha256', 'test'),
        'status' => 'pending',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

it('previews scoped row and file counts without disclosing storage paths', function (): void {
    webProduct($this->store, $this->owner);
    Storage::disk('public')->put("media/stores/{$this->store->id}/a.webp", 'image-data');
    Storage::disk('local')->put("payment-evidence/stores/{$this->store->id}/a.png", 'proof');
    Storage::disk('local')->put("imports/stores/{$this->store->id}/preview.csv", 'preview');

    $this->actingAs($this->superadmin)
        ->getJson(route('admin.stores.lifecycle-impact', $this->store))
        ->assertOk()
        ->assertJsonPath('store_id', $this->store->id)
        ->assertJsonPath('store_name', $this->store->name)
        ->assertJsonPath('counts.products', 1)
        ->assertJsonPath('public_images.files', 1)
        ->assertJsonPath('public_images.bytes', 10)
        ->assertJsonPath('private_payment_evidence.files', 1)
        ->assertJsonPath('import_previews.files', 1)
        ->assertJsonPath('import_previews.bytes', 7)
        ->assertJsonMissingPath('public_images.paths');
});

it('hard resets selected tenant using new ID, removes only tenant data/files, and preserves user/global/shared data', function (): void {
    $product = webProduct($this->store, $this->owner);
    $modifierGroupId = (string) Str::uuid();
    $modifierOptionId = (string) Str::uuid();
    $productModifierId = (string) Str::uuid();
    DB::table('modifier_groups')->insert([
        'id' => $modifierGroupId, 'store_id' => $this->store->id, 'name' => 'Level',
        'active' => 1, 'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('modifier_options')->insert([
        'id' => $modifierOptionId, 'store_id' => $this->store->id, 'group_id' => $modifierGroupId,
        'name' => 'Pedas', 'price_delta' => 0, 'active' => 1,
        'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('product_modifier_groups')->insert([
        'id' => $productModifierId, 'store_id' => $this->store->id,
        'product_id' => $product->id, 'modifier_group_id' => $modifierGroupId,
        'required' => 0, 'min_select' => 0, 'max_select' => 1,
        'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    DB::table('legacy_sync_previews')->insert([
        'id' => (string) Str::uuid(), 'user_id' => $this->owner->id,
        'store_id' => $this->store->id, 'device_id' => 'device-1',
        'snapshot_id' => (string) Str::uuid(), 'batch_index' => 0, 'batch_count' => 1,
        'snapshot_entities' => '{}', 'batch_entities' => '{}', 'source' => '{}',
        'provenance' => 'owner_attested', 'owner_attested' => 1,
        'payload_hash' => str_repeat('a', 64), 'expires_at' => now()->addMinutes(5),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('web_pos_idempotency')->insert([
        'store_id' => $this->store->id, 'user_id' => $this->owner->id,
        'idempotency_key' => (string) Str::uuid(), 'request_hash' => str_repeat('b', 64),
        'sale_id' => (string) Str::uuid(), 'receipt_snapshot' => json_encode(['customer_name' => 'Tenant test']),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $cashier = makeMember($this->store, 'cashier');
    $otherStore = Store::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Toko Kedua']);
    DB::table('modifier_groups')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $otherStore->id, 'name' => 'Level cabang 2',
        'active' => 1, 'created_at' => 1, 'updated_at' => 1, 'sync_version' => 0,
    ]);
    $this->owner->stores()->attach($otherStore->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    $this->owner->assignRole('owner');
    $cashier->stores()->attach($otherStore->id, ['role' => 'cashier']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    $cashier->assignRole('cashier');
    $cashier->forceFill(['current_store_id' => $this->store->id])->save();
    $this->owner->forceFill(['current_store_id' => $otherStore->id])->save();
    $otherProduct = webProduct($otherStore, $this->owner, ['name' => 'Kopi Cabang 2']);
    $this->owner->forceFill(['current_store_id' => $this->store->id])->save();

    Storage::disk('public')->put("media/stores/{$this->store->id}/a.webp", 'old-public-image');
    Storage::disk('public')->put("media/stores/{$otherStore->id}/keep.webp", 'other-image');
    Storage::disk('local')->put("payment-evidence/stores/{$this->store->id}/a.png", 'old-proof');
    Storage::disk('local')->put("payment-evidence/stores/{$otherStore->id}/keep.png", 'other-proof');
    Storage::disk('local')->put("imports/stores/{$this->store->id}/preview.csv", 'old-preview');
    Storage::disk('local')->put("imports/stores/{$otherStore->id}/keep.csv", 'other-preview');
    Storage::disk('local')->put('imports/legacy-preview.csv', 'legacy-unscoped');
    Storage::disk('local')->put("member-avatars/users/{$cashier->id}/avatar.webp", 'profile-photo');
    lifecycleEvidence($this->store, $cashier, "payment-evidence/stores/{$this->store->id}/a.png");
    $attendanceId = (string) Str::uuid();
    $attendancePhoto = "attendance/stores/{$this->store->id}/{$attendanceId}/checkin.jpg";
    DB::table('attendance_records')->insert([
        'id' => $attendanceId, 'store_id' => $this->store->id, 'user_id' => $cashier->id,
        'employee_name_snapshot' => $cashier->name, 'role_snapshot' => 'cashier', 'work_date' => '2026-12-16',
        'check_in_at' => ms(), 'check_in_verification_status' => 'verified',
        'check_in_photo_path' => $attendancePhoto, 'check_in_photo_sha256' => hash('sha256', 'selfie'),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Storage::disk('local')->put($attendancePhoto, 'private-selfie');

    $this->actingAs($this->superadmin)
        ->getJson(route('admin.stores.lifecycle-impact', $this->store))
        ->assertOk()
        ->assertJsonPath('counts.modifier_groups', 1)
        ->assertJsonPath('counts.modifier_options', 1)
        ->assertJsonPath('counts.product_modifier_groups', 1)
        ->assertJsonPath('counts.legacy_sync_previews', 1)
        ->assertJsonPath('counts.web_pos_idempotency', 1)
        ->assertJsonPath('counts.attendance_records', 1)
        ->assertJsonPath('private_attendance_photos.files', 1);

    $oldId = $this->store->id;
    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.hard-reset', $this->store), lifecyclePayload($this->store, 'hard-reset'))
        ->assertRedirect();

    $replacementId = $this->store->fresh()->replacement_store_id;
    expect($replacementId)->not->toBeNull()->not->toBe($oldId)
        ->and($this->store->fresh()->archived_at)->not->toBeNull()
        ->and(Store::query()->find($replacementId)->name)->toBe('Toko Aman')
        ->and(Product::withoutGlobalScopes()->where('store_id', $oldId)->count())->toBe(0)
        ->and(Product::withoutGlobalScopes()->where('store_id', $replacementId)->count())->toBe(0)
        ->and(DB::table('modifier_groups')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('modifier_options')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('product_modifier_groups')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('legacy_sync_previews')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('web_pos_idempotency')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('attendance_records')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('modifier_groups')->where('store_id', $otherStore->id)->count())->toBe(1)
        ->and(Product::withoutGlobalScopes()->find($otherProduct->id))->not->toBeNull()
        ->and(User::query()->find($cashier->id))->not->toBeNull()
        ->and($cashier->fresh()->current_store_id)->toBe($replacementId)
        ->and($otherStore->users()->whereKey($cashier->id)->exists())->toBeTrue()
        ->and($this->store->fresh()->users()->exists())->toBeFalse()
        ->and(Store::query()->find($replacementId)->users()->whereKey($cashier->id)->exists())->toBeTrue();

    expect(Storage::disk('public')->allFiles("media/stores/{$oldId}"))->toBeEmpty()
        ->and(Storage::disk('local')->allFiles("payment-evidence/stores/{$oldId}"))->toBeEmpty()
        ->and(Storage::disk('local')->allFiles("attendance/stores/{$oldId}"))->toBeEmpty()
        ->and(Storage::disk('local')->allFiles("imports/stores/{$oldId}"))->toBeEmpty()
        ->and(Storage::disk('local')->exists("imports/stores/{$otherStore->id}/keep.csv"))->toBeTrue()
        ->and(Storage::disk('local')->exists('imports/legacy-preview.csv'))->toBeTrue()
        ->and(Storage::disk('public')->exists("media/stores/{$otherStore->id}/keep.webp"))->toBeTrue()
        ->and(Storage::disk('local')->exists("payment-evidence/stores/{$otherStore->id}/keep.png"))->toBeTrue()
        ->and(Storage::disk('local')->exists("member-avatars/users/{$cashier->id}/avatar.webp"))->toBeTrue();

    $this->actingAs($cashier)
        ->getJson('/api/v1/sync/pull?entity=products&since=0', ['X-Store-Id' => (string) $oldId])
        ->assertForbidden();
    expect(StoreLifecyclePurge::query()->where('store_id', $oldId)->firstOrFail()->status)->toBe('complete');
    expect(DB::table('model_has_roles')->where('team_id', $oldId)->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('team_id', $otherStore->id)->exists())->toBeTrue()
        ->and(DB::table('model_has_roles')->where('team_id', 0)->exists())->toBeTrue();
});

it('permanently deletes only selected tenant while preserving shared accounts, other store and global platform data', function (): void {
    $cashier = makeMember($this->store, 'cashier');
    $otherStore = Store::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Toko Kedua']);
    $this->owner->stores()->attach($otherStore->id, ['role' => 'owner']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    $this->owner->assignRole('owner');
    $cashier->stores()->attach($otherStore->id, ['role' => 'cashier']);
    app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($otherStore->id);
    $cashier->assignRole('cashier');
    $product = webProduct($this->store, $this->owner);
    $this->owner->forceFill(['current_store_id' => $otherStore->id])->save();
    $otherProduct = webProduct($otherStore, $this->owner, ['name' => 'Kopi Cabang 2']);
    $this->owner->forceFill(['current_store_id' => $this->store->id])->save();

    Storage::disk('public')->put("media/stores/{$this->store->id}/a.webp", 'old-image');
    Storage::disk('public')->put("media/stores/{$otherStore->id}/keep.webp", 'other-image');
    Storage::disk('local')->put("payment-evidence/stores/{$this->store->id}/a.png", 'old-proof');
    Storage::disk('local')->put("payment-evidence/stores/{$otherStore->id}/keep.png", 'other-proof');
    Storage::disk('local')->put("member-avatars/users/{$cashier->id}/avatar.webp", 'profile-photo');
    lifecycleEvidence($this->store, $cashier, "payment-evidence/stores/{$this->store->id}/a.png");

    $storeId = $this->store->id;
    $this->actingAs($this->superadmin)
        ->delete(route('admin.stores.delete-permanent', $this->store), lifecyclePayload($this->store, 'delete-permanent'))
        ->assertRedirect(route('admin.stores.index'))
        ->assertSessionHas('store_lifecycle_purge_id');

    expect(Store::query()->find($storeId))->toBeNull()
        ->and(Product::withoutGlobalScopes()->where('store_id', $storeId)->count())->toBe(0)
        ->and(Product::withoutGlobalScopes()->find($otherProduct->id))->not->toBeNull()
        ->and(User::query()->find($this->owner->id))->not->toBeNull()
        ->and(User::query()->find($cashier->id))->not->toBeNull()
        ->and($this->owner->fresh()->current_store_id)->toBe($otherStore->id)
        ->and($otherStore->users()->whereKey($cashier->id)->exists())->toBeTrue()
        ->and(DB::table('roles')->where('name', 'superadmin')->exists())->toBeTrue()
        ->and(DB::table('model_has_roles')->where('team_id', $storeId)->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('team_id', $otherStore->id)->exists())->toBeTrue()
        ->and(DB::table('model_has_roles')->where('team_id', 0)->exists())->toBeTrue();

    expect(Storage::disk('public')->allFiles("media/stores/{$storeId}"))->toBeEmpty()
        ->and(Storage::disk('local')->allFiles("payment-evidence/stores/{$storeId}"))->toBeEmpty()
        ->and(Storage::disk('public')->exists("media/stores/{$otherStore->id}/keep.webp"))->toBeTrue()
        ->and(Storage::disk('local')->exists("payment-evidence/stores/{$otherStore->id}/keep.png"))->toBeTrue()
        ->and(Storage::disk('local')->exists("member-avatars/users/{$cashier->id}/avatar.webp"))->toBeTrue()
        ->and(StoreLifecyclePurge::query()->where('store_id', $storeId)->firstOrFail()->status)->toBe('complete');
});

it('transfers active store roles and repairs legacy or inactive store pointers on hard reset', function (): void {
    foreach (['admin', 'employee'] as $role) {
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId(null);
        \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
        $member = User::factory()->create(['current_store_id' => $this->store->id]);
        $member->stores()->attach($this->store->id, ['role' => $role]);
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
        $member->assignRole($role);
        $members[$role] = $member;
    }
    $inactive = User::factory()->create(['current_store_id' => $this->store->id, 'deactivated_at' => now()]);
    $inactive->stores()->attach($this->store->id, ['role' => 'cashier']);
    $legacy = User::factory()->create(['current_store_id' => $this->store->id]);

    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.hard-reset', $this->store), lifecyclePayload($this->store, 'hard-reset'))
        ->assertRedirect();

    $replacementId = $this->store->fresh()->replacement_store_id;
    foreach ($members as $role => $member) {
        expect($member->fresh()->current_store_id)->toBe($replacementId)
            ->and(DB::table('store_user')->where('store_id', $replacementId)->where('user_id', $member->id)->value('role'))->toBe($role)
            ->and(DB::table('model_has_roles')->where('team_id', $replacementId)->where('model_id', $member->id)->exists())->toBeTrue();
    }
    expect($inactive->fresh()->current_store_id)->toBeNull()
        ->and($legacy->fresh()->current_store_id)->toBeNull()
        ->and($this->store->fresh()->users()->count())->toBe(0);
});

it('rejects destructive actions when superadmin password changed after request authentication', function (): void {
    config()->set('store_lifecycle.destructive_enabled', true);
    webProduct($this->store, $this->owner);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    foreach (['hard-reset', 'delete-permanent'] as $action) {
        DB::table('users')->where('id', $this->superadmin->id)->update([
            'password' => \Illuminate\Support\Facades\Hash::make('password'),
        ]);
        $rotated = false;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use (&$rotated): void {
            if (! $rotated && str_contains($query->sql, 'update "stores"') && str_contains($query->sql, 'archived_at')) {
                $rotated = true;
                DB::table('users')->where('id', $this->superadmin->id)->update([
                    'password' => \Illuminate\Support\Facades\Hash::make('new-password'),
                ]);
            }
        });
        $route = $action === 'hard-reset' ? 'admin.stores.hard-reset' : 'admin.stores.delete-permanent';
        $verb = $action === 'hard-reset' ? 'post' : 'delete';
        $url = route($route, $this->store);
        $payload = lifecyclePayload($this->store, $action);

        $this->actingAs($this->superadmin->fresh())
            ->{$verb}($url, $payload)
            ->assertSessionHasErrors('password');

        expect($rotated)->toBeTrue()
            ->and(Store::query()->whereKey($this->store->id)->exists())->toBeTrue()
            ->and($this->store->fresh()->archived_at)->toBeNull()
            ->and(Product::withoutGlobalScopes()->where('store_id', $this->store->id)->count())->toBe(1)
            ->and(StoreLifecyclePurge::query()->count())->toBe(0);
    }
});

it('requires feature enablement, correct actor password and exact typed confirmation before any mutation', function (): void {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    config()->set('store_lifecycle.destructive_enabled', false);
    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.hard-reset', $this->store), lifecyclePayload($this->store, 'hard-reset'))
        ->assertStatus(503);
    expect(Store::query()->count())->toBe(1);

    config()->set('store_lifecycle.destructive_enabled', true);
    $payload = lifecyclePayload($this->store, 'hard-reset');
    $payload['password'] = 'wrong-password';
    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.hard-reset', $this->store), $payload)
        ->assertSessionHasErrors('password');
    $payload = lifecyclePayload($this->store, 'hard-reset');
    $payload['confirmation_phrase'] = 'RESET '.($this->store->id + 1);
    $this->post(route('admin.stores.hard-reset', $this->store), $payload)
        ->assertSessionHasErrors('confirmation_phrase');
    $payload = lifecyclePayload($this->store, 'hard-reset');
    $payload['backup_reference'] = '';
    $this->post(route('admin.stores.hard-reset', $this->store), $payload)
        ->assertSessionHasErrors('backup_reference');
    expect(Store::query()->count())->toBe(1)
        ->and(StoreLifecyclePurge::query()->count())->toBe(0);
});

it('does not allow non-superadmin destructive access and rejects reset of archived stores', function (): void {
    $this->actingAs($this->owner)
        ->post(route('admin.stores.hard-reset', $this->store), lifecyclePayload($this->store, 'hard-reset'))
        ->assertForbidden();
    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.archive', $this->store), ['confirmation' => 'ARSIPKAN'])
        ->assertRedirect();
    $this->post(route('admin.stores.hard-reset', $this->store), lifecyclePayload($this->store, 'hard-reset'))
        ->assertStatus(422);
    expect(Store::query()->count())->toBe(1)
        ->and(StoreLifecyclePurge::query()->count())->toBe(0);
});

it('retries storage cleanup idempotently and requires superadmin reauthentication', function (): void {
    $purge = StoreLifecyclePurge::query()->create([
        'id' => (string) Str::uuid(),
        'store_id' => $this->store->id,
        'actor_user_id' => $this->superadmin->id,
        'store_name' => $this->store->name,
        'action' => 'delete',
        'status' => 'pending',
        'media_disk' => 'public',
        'backup_reference' => 'backup-verified-20261204',
        'reason' => 'Retry filesystem cleanup after transient storage issue.',
    ]);

    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.purge.retry', $purge), ['password' => 'wrong-password'])
        ->assertSessionHasErrors('password');
    $this->post(route('admin.stores.purge.retry', $purge), ['password' => 'password'])
        ->assertSessionHas('success');
    expect($purge->fresh()->status)->toBe('complete');
    $this->post(route('admin.stores.purge.retry', $purge), ['password' => 'password'])
        ->assertSessionHas('success');
    expect($purge->fresh()->status)->toBe('complete');
});
