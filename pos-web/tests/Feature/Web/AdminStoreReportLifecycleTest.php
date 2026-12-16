<?php

use App\Actions\Store\RotateStore;
use App\Models\Store;
use App\Models\StoreLifecyclePurge;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    config()->set('store_lifecycle.destructive_enabled', true);
    Storage::fake('public');
    Storage::fake('local');

    $this->owner = User::factory()->create();
    $this->store = Store::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Toko Laporan']);
    seedRoles();
    $this->owner->stores()->attach($this->store->id, ['role' => 'owner']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    $this->owner->assignRole('owner');
    $this->owner->forceFill(['current_store_id' => $this->store->id])->save();
    $this->superadmin = makeSuperadmin();
});

function superadminReportResetPayload(Store $store): array
{
    $action = app(RotateStore::class);
    $impact = $action->impact($store);

    return [
        'confirmation_name' => $store->name,
        'confirmation_phrase' => 'RESET LAPORAN '.$store->id,
        'password' => 'password',
        'reason' => 'Permintaan pemilik untuk membersihkan data uji.',
        'backup_reference' => 'backup-laporan-20261216',
        'impact_fingerprint' => $action->impactHash($impact),
        'acknowledge_irreversible' => '1',
    ];
}

function superadminReportResetSale(Store $store, string $id, int $amount = 12000): string
{
    DB::table('sales')->insert([
        'id' => $id,
        'store_id' => $store->id,
        'number' => 'RPT-'.$id,
        'subtotal' => $amount,
        'discount' => 0,
        'tax' => 0,
        'total' => $amount,
        'paid' => $amount,
        'change_due' => 0,
        'payment_method' => 'cash',
        'status' => 'completed',
        'opened_at' => ms(),
        'sold_at' => ms(),
        'created_at' => ms(),
        'updated_at' => ms(),
        'deleted_at' => null,
        'sync_version' => 1,
    ]);

    return $id;
}

it('shows impact for only the requested store and requires superadmin access', function (): void {
    superadminReportResetSale($this->store, 'report-reset-sale');
    $other = makeStore('Toko Lain');
    superadminReportResetSale($other, 'other-report-sale');

    $this->actingAs($this->superadmin)
        ->getJson(route('admin.stores.report-reset.impact', $this->store))
        ->assertOk()
        ->assertJsonPath('store_id', $this->store->id)
        ->assertJsonPath('counts.sales', 1)
        ->assertJsonPath('archived', false);

    $this->actingAs($this->owner)
        ->getJson(route('admin.stores.report-reset.impact', $this->store))
        ->assertForbidden();
});

it('rotates outlet ID, preserves product catalog and removes only report rows', function (): void {
    $oldId = (int) $this->store->id;
    $prefix = "media/stores/{$oldId}";
    $productHash = str_repeat('a', 64);
    $qrisHash = str_repeat('b', 64);
    $productImage = "{$prefix}/{$productHash}.webp";
    $qrisImage = "{$prefix}/{$qrisHash}.png";
    Storage::disk('public')->put($productImage, 'catalog-image');
    Storage::disk('public')->put($qrisImage, 'qris-image');
    Storage::disk('public')->put("{$prefix}/logo.webp", 'store-logo');
    Storage::disk('local')->put("payment-evidence/stores/{$oldId}/proof.png", 'private-proof');

    $category = (string) Str::uuid();
    DB::table('categories')->insert([
        'id' => $category, 'store_id' => $oldId, 'name' => 'Roti', 'sort_order' => 0,
        'created_at' => ms(), 'updated_at' => ms(), 'deleted_at' => null, 'sync_version' => 1,
    ]);
    $product = (string) Str::uuid();
    $mediaId = (string) Str::uuid();
    DB::table('products')->insert([
        'id' => $product,
        'store_id' => $oldId,
        'category_id' => $category,
        'name' => 'Roti Tawar',
        'price' => 18000,
        'cost' => 0,
        'track_stock' => 1,
        'stock' => 9,
        'image_path' => 'media://'.$mediaId,
        'active' => 1,
        'created_at' => ms(),
        'updated_at' => ms(),
        'sync_version' => 1,
    ]);
    $group = (string) Str::uuid();
    $option = (string) Str::uuid();
    $relation = (string) Str::uuid();
    DB::table('modifier_groups')->insert([
        'id' => $group, 'store_id' => $oldId, 'name' => 'Level', 'sort_order' => 0, 'active' => 1,
        'created_at' => ms(), 'updated_at' => ms(), 'deleted_at' => null, 'sync_version' => 1,
    ]);
    DB::table('modifier_options')->insert([
        'id' => $option, 'store_id' => $oldId, 'group_id' => $group, 'name' => 'Pedas',
        'price_delta' => 0, 'sort_order' => 0, 'active' => 1,
        'created_at' => ms(), 'updated_at' => ms(), 'deleted_at' => null, 'sync_version' => 1,
    ]);
    DB::table('product_modifier_groups')->insert([
        'id' => $relation, 'store_id' => $oldId, 'product_id' => $product, 'modifier_group_id' => $group,
        'required' => 0, 'min_select' => 0, 'max_select' => 1, 'sort_order' => 0,
        'created_at' => ms(), 'updated_at' => ms(), 'deleted_at' => null, 'sync_version' => 1,
    ]);
    $storeLogo = "{$prefix}/logo.webp";
    $this->store->forceFill(['logo_path' => $storeLogo])->save();
    DB::table('store_pos_settings')->insert([
        'store_id' => $oldId,
        'receipt_settings' => json_encode(['footer' => 'Terima kasih']),
        'qris_payload' => 'QRIS-STATIC-PAYLOAD',
        'qris_image_path' => $qrisImage,
        'receipt_logo_path' => $storeLogo,
        'checkout_settings' => json_encode(['tax_type' => 'ppn']),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('media')->insert([
        'id' => $mediaId, 'store_id' => $oldId, 'mime' => 'image/webp', 'width' => 100, 'height' => 100,
        'bytes' => 13, 'hash' => $productHash, 'data' => null,
        'remote_url' => "https://app.carubra.com/{$productImage}",
        'created_at' => ms(), 'updated_at' => ms(), 'deleted_at' => null, 'sync_version' => 1,
    ]);
    $saleId = superadminReportResetSale($this->store, 'report-reset-sale');
    DB::table('sale_payment_evidence')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $oldId, 'sale_id' => $saleId,
        'uploaded_by_user_id' => $this->owner->id, 'origin_device' => 'device-test',
        'idempotency_key' => (string) Str::uuid(), 'payment_method' => 'qris', 'amount' => 12000,
        'file_path' => "payment-evidence/stores/{$oldId}/proof.png", 'mime_type' => 'image/png',
        'bytes' => 13, 'sha256' => hash('sha256', 'private-proof'), 'status' => 'pending',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $response = $this->actingAs($this->superadmin)
        ->post(route('admin.stores.report-reset', $this->store), superadminReportResetPayload($this->store));

    $newId = (int) $this->store->fresh()->replacement_store_id;
    $response->assertRedirect(route('admin.stores.show', $newId))->assertSessionHas('success');

    $newPrefix = "media/stores/{$newId}";
    expect($newId)->not->toBe($oldId)
        ->and($this->store->fresh()->archived_at)->not->toBeNull()
        ->and((int) DB::table('products')->where('id', $product)->value('store_id'))->toBe($newId)
        ->and(DB::table('products')->where('id', $product)->value('stock'))->toBe(9)
        ->and(DB::table('products')->where('id', $product)->value('image_path'))->toBe('media://'.$mediaId)
        ->and((int) DB::table('categories')->where('id', $category)->value('store_id'))->toBe($newId)
        ->and((int) DB::table('modifier_groups')->where('id', $group)->value('store_id'))->toBe($newId)
        ->and((int) DB::table('modifier_options')->where('id', $option)->value('store_id'))->toBe($newId)
        ->and((int) DB::table('product_modifier_groups')->where('id', $relation)->value('store_id'))->toBe($newId)
        ->and((int) DB::table('media')->where('id', $mediaId)->value('store_id'))->toBe($newId)
        ->and(DB::table('media')->where('id', $mediaId)->value('remote_url'))->toBe("https://app.carubra.com/{$newPrefix}/{$productHash}.webp")
        ->and($this->store->fresh()->replacement_store_id)->toBe($newId)
        ->and(Store::query()->findOrFail($newId)->logo_path)->toBe("{$newPrefix}/logo.webp")
        ->and((int) DB::table('store_pos_settings')->where('store_id', $newId)->count())->toBe(1)
        ->and(DB::table('store_pos_settings')->where('store_id', $newId)->value('qris_payload'))->toBe('QRIS-STATIC-PAYLOAD')
        ->and(DB::table('store_pos_settings')->where('store_id', $newId)->value('qris_image_path'))->toBe("{$newPrefix}/{$qrisHash}.png")
        ->and(DB::table('sales')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('sales')->where('store_id', $newId)->count())->toBe(0)
        ->and((int) $this->owner->fresh()->current_store_id)->toBe($newId)
        ->and(DB::table('sale_payment_evidence')->where('store_id', $oldId)->count())->toBe(0)
        ->and(StoreLifecyclePurge::query()->where('store_id', $oldId)->where('action', 'report_reset')->count())->toBe(1)
        ->and(StoreLifecyclePurge::query()->where('store_id', $oldId)->where('action', 'report_reset')->value('backup_reference'))
        ->toBe('backup-laporan-20261216')
        ->and(Storage::disk('public')->get("{$newPrefix}/{$productHash}.webp"))->toBe('catalog-image')
        ->and(Storage::disk('public')->exists($productImage))->toBeFalse()
        ->and(Storage::disk('public')->get("{$newPrefix}/{$qrisHash}.png"))->toBe('qris-image')
        ->and(Storage::disk('public')->get("{$newPrefix}/logo.webp"))->toBe('store-logo')
        ->and(Storage::disk('local')->exists("payment-evidence/stores/{$oldId}/proof.png"))->toBeFalse();
});

it('rejects feature-disabled, wrong password and incorrect confirmation before changing data', function (): void {
    superadminReportResetSale($this->store, 'report-reset-sale');
    $payload = superadminReportResetPayload($this->store);

    config()->set('store_lifecycle.destructive_enabled', false);
    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.report-reset', $this->store), $payload)
        ->assertStatus(503);

    config()->set('store_lifecycle.destructive_enabled', true);
    $payload['password'] = 'incorrect';
    $this->post(route('admin.stores.report-reset', $this->store), $payload)->assertSessionHasErrors('password');
    $payload = superadminReportResetPayload($this->store);
    $payload['confirmation_phrase'] = 'RESET '.$this->store->id;
    $this->post(route('admin.stores.report-reset', $this->store), $payload)->assertSessionHasErrors('confirmation_phrase');
    $payload = superadminReportResetPayload($this->store);
    $payload['backup_reference'] = '';
    $this->post(route('admin.stores.report-reset', $this->store), $payload)->assertSessionHasErrors('backup_reference');

    expect(DB::table('sales')->where('store_id', $this->store->id)->count())->toBe(1)
        ->and($this->store->fresh()->archived_at)->toBeNull()
        ->and(StoreLifecyclePurge::query()->count())->toBe(0);
});

it('rejects a stale impact fingerprint and a changed outlet name before mutation', function (): void {
    superadminReportResetSale($this->store, 'report-reset-sale');
    $payload = superadminReportResetPayload($this->store);

    superadminReportResetSale($this->store, 'report-reset-sale-added-after-preview');
    $this->actingAs($this->superadmin)
        ->post(route('admin.stores.report-reset', $this->store), $payload)
        ->assertStatus(422);

    expect(DB::table('sales')->where('store_id', $this->store->id)->count())->toBe(2)
        ->and($this->store->fresh()->archived_at)->toBeNull()
        ->and(StoreLifecyclePurge::query()->count())->toBe(0);

    $payload = superadminReportResetPayload($this->store);
    DB::table('stores')->where('id', $this->store->id)->update(['name' => 'Toko Berubah']);
    $this->post(route('admin.stores.report-reset', $this->store), $payload)
        ->assertSessionHasErrors('confirmation_name');

    expect(DB::table('sales')->where('store_id', $this->store->id)->count())->toBe(2)
        ->and(StoreLifecyclePurge::query()->count())->toBe(0);
});
