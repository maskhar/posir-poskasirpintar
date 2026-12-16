<?php

use App\Actions\Store\RotateStore;
use App\Models\Store;
use App\Models\StoreLifecyclePurge;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    config()->set('store_lifecycle.destructive_enabled', true);
    Storage::fake('public');
    Storage::fake('local');

    $this->owner = User::factory()->create(['onboarding_status' => 'completed']);
    $this->store = Store::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Toko Pemilik']);
    seedRoles();
    $this->owner->stores()->attach($this->store->id, ['role' => 'owner']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->store->id);
    $this->owner->assignRole('owner');
    $this->owner->forceFill(['current_store_id' => $this->store->id])->save();
});

function ownerStoreLifecyclePayload(Store $store, string $mode, ?string $impactHash = null): array
{
    $action = app(RotateStore::class);
    $prefix = match ($mode) {
        'report_reset' => 'LAPORAN',
        'hard_reset' => 'RESET',
        default => 'HAPUS',
    };

    return [
        'confirmation_name' => $store->name,
        'confirmation_phrase' => "{$prefix} {$store->id}",
        'password' => 'password',
        'reason' => 'Permintaan pemilik untuk mengelola data outlet.',
        'backup_reference' => 'backup-owner-20261216',
        'acknowledge_irreversible' => '1',
        'impact_hash' => $impactHash ?? $action->impactHash($action->impact($store)),
    ];
}

function ownerLifecycleSale(Store $store, string $saleId = 'owner-lifecycle-sale'): void
{
    DB::table('sales')->insert([
        'id' => $saleId,
        'store_id' => $store->id,
        'number' => 'OWNER-'.$saleId,
        'subtotal' => 12000,
        'discount' => 0,
        'tax' => 0,
        'total' => 12000,
        'paid' => 12000,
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
}

it('renders outlet lifecycle controls only for owner and reports the impact hash', function (): void {
    $this->actingAs($this->owner)
        ->get(route('store.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Store/Edit')
            ->where('destructive_actions_enabled', true)
            ->where('can_delete_outlet', false));

    $this->actingAs($this->owner)
        ->getJson(route('store.lifecycle-impact'))
        ->assertOk()
        ->assertJsonPath('store_id', $this->store->id)
        ->assertJsonPath('counts.sales', 0)
        ->assertJsonStructure(['impact_hash', 'warning', 'backup_warning']);

    $cashier = makeMember($this->store, 'cashier');
    $this->actingAs($cashier)->get(route('store.edit'))->assertForbidden();
    $this->actingAs($cashier)->getJson(route('store.lifecycle-impact'))->assertForbidden();
});

it('allows read-only impact preview while destructive actions are disabled', function (): void {
    config()->set('store_lifecycle.destructive_enabled', false);

    $this->actingAs($this->owner)
        ->getJson(route('store.lifecycle-impact'))
        ->assertOk()
        ->assertJsonPath('store_id', $this->store->id);

    $this->actingAs($this->owner)
        ->post(route('store.report-reset'), ownerStoreLifecyclePayload($this->store, 'report_reset'))
        ->assertStatus(503);

    expect($this->store->fresh()->archived_at)->toBeNull();
});

it('rotates store ID for report reset and preserves catalog, stock, modifiers, vouchers, settings and media', function (): void {
    $oldId = (int) $this->store->id;
    $categoryId = (string) Str::uuid();
    $productId = (string) Str::uuid();
    $mediaId = (string) Str::uuid();
    $modifierGroupId = (string) Str::uuid();
    $voucherId = (string) Str::uuid();
    $modifierOptionId = (string) Str::uuid();
    $productModifierId = (string) Str::uuid();
    DB::table('categories')->insert([
        'id' => $categoryId, 'store_id' => $oldId, 'name' => 'Roti', 'sort_order' => 0,
        'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);
    DB::table('media')->insert([
        'id' => $mediaId, 'store_id' => $oldId, 'mime' => 'image/png', 'width' => 4, 'height' => 4,
        'bytes' => 4, 'hash' => hash('sha256', 'png'), 'data' => null,
        'remote_url' => 'https://storage.test/media/stores/'.$oldId.'/product.png',
        'origin_device' => 'device-owner', 'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);
    DB::table('products')->insert([
        'id' => $productId, 'store_id' => $oldId, 'category_id' => $categoryId,
        'name' => 'Roti Manis', 'sku' => 'SKU-ROTI', 'price' => 10000, 'cost' => 3000,
        'track_stock' => 1, 'stock' => 17, 'image_path' => 'media://'.$mediaId, 'active' => 1,
        'origin_device' => 'device-owner', 'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 3,
    ]);
    DB::table('modifier_groups')->insert([
        'id' => $modifierGroupId, 'store_id' => $oldId, 'name' => 'Rasa', 'sort_order' => 0,
        'active' => 1, 'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);
    DB::table('modifier_options')->insert([
        'id' => $modifierOptionId, 'store_id' => $oldId, 'group_id' => $modifierGroupId,
        'name' => 'Manis', 'price_delta' => 2000, 'sort_order' => 0, 'active' => 1,
        'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);
    DB::table('product_modifier_groups')->insert([
        'id' => $productModifierId, 'store_id' => $oldId, 'product_id' => $productId,
        'modifier_group_id' => $modifierGroupId, 'required' => 1, 'min_select' => 1,
        'max_select' => 1, 'sort_order' => 0, 'created_at' => ms(), 'updated_at' => ms(), 'sync_version' => 1,
    ]);
    DB::table('discount_vouchers')->insert([
        'id' => $voucherId, 'store_id' => $oldId, 'code' => 'ROTI10', 'name' => 'Diskon Roti',
        'discount_type' => 'percent', 'discount_value' => 1000, 'min_subtotal' => 0, 'active' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('store_pos_settings')->insert([
        'store_id' => $oldId, 'receipt_settings' => json_encode(['show_store_name' => true]),
        'checkout_settings' => json_encode(['tax_enabled' => true]), 'qris_payload' => 'payload',
        'qris_image_path' => "media/stores/{$oldId}/qris/qr.png",
        'receipt_logo_path' => "media/stores/{$oldId}/receipt-logo/logo.png",
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->store->forceFill(['logo_path' => "media/stores/{$oldId}/profile/store-logo.png"])->save();
    Storage::disk('public')->put("media/stores/{$oldId}/product.png", 'product-image');
    Storage::disk('public')->put("media/stores/{$oldId}/qris/qr.png", 'qris-image');
    Storage::disk('public')->put("media/stores/{$oldId}/receipt-logo/logo.png", 'receipt-logo');
    Storage::disk('public')->put("media/stores/{$oldId}/profile/store-logo.png", 'store-logo');
    Storage::disk('local')->put("payment-evidence/stores/{$oldId}/payment.png", 'proof');
    ownerLifecycleSale($this->store);
    DB::table('sale_payment_evidence')->insert([
        'id' => (string) Str::uuid(), 'store_id' => $oldId, 'sale_id' => 'owner-lifecycle-sale',
        'uploaded_by_user_id' => $this->owner->id, 'origin_device' => 'device-owner',
        'idempotency_key' => (string) Str::uuid(), 'payment_method' => 'qris', 'amount' => 12000,
        'file_path' => "payment-evidence/stores/{$oldId}/payment.png", 'mime_type' => 'image/png',
        'bytes' => 5, 'sha256' => hash('sha256', 'proof'), 'status' => 'pending',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $cashier = makeMember($this->store, 'cashier');
    $this->owner->forceFill(['current_store_id' => $oldId])->save();
    $cashier->forceFill(['current_store_id' => $oldId])->save();

    $response = $this->actingAs($this->owner)->post(
        route('store.report-reset'),
        ownerStoreLifecyclePayload($this->store, 'report_reset'),
    );

    $replacementId = (int) $this->store->fresh()->replacement_store_id;
    $response->assertRedirect(route('stores.select'))->assertSessionHas('success');
    expect($replacementId)->not->toBe($oldId)
        ->and($this->store->fresh()->archived_at)->not->toBeNull()
        ->and(DB::table('products')->where('id', $productId)->value('store_id'))->toBe($replacementId)
        ->and(DB::table('products')->where('id', $productId)->value('stock'))->toBe(17)
        ->and(DB::table('categories')->where('id', $categoryId)->value('store_id'))->toBe($replacementId)
        ->and(DB::table('discount_vouchers')->where('id', $voucherId)->value('store_id'))->toBe($replacementId)
        ->and(DB::table('modifier_options')->where('id', $modifierOptionId)->value('store_id'))->toBe($replacementId)
        ->and(DB::table('product_modifier_groups')->where('id', $productModifierId)->value('store_id'))->toBe($replacementId)
        ->and(DB::table('store_pos_settings')->where('store_id', $replacementId)->value('qris_payload'))->toBe('payload')
        ->and(DB::table('store_pos_settings')->where('store_id', $replacementId)->value('qris_image_path'))
        ->toBe("media/stores/{$replacementId}/qris/qr.png")
        ->and(DB::table('media')->where('id', $mediaId)->value('remote_url'))
        ->toBe("https://storage.test/media/stores/{$replacementId}/product.png")
        ->and($this->store->fresh()->replacement_store_id)->toBe($replacementId)
        ->and(Store::query()->whereKey($replacementId)->value('logo_path'))
        ->toBe("media/stores/{$replacementId}/profile/store-logo.png")
        ->and(DB::table('store_pos_settings')->where('store_id', $replacementId)->value('receipt_logo_path'))
        ->toBe("media/stores/{$replacementId}/receipt-logo/logo.png")
        ->and(DB::table('sales')->where('store_id', $oldId)->count())->toBe(0)
        ->and(DB::table('sales')->where('store_id', $replacementId)->count())->toBe(0)
        ->and(DB::table('sale_payment_evidence')->where('store_id', $oldId)->count())->toBe(0)
        ->and($this->owner->fresh()->current_store_id)->toBe($replacementId)
        ->and($cashier->fresh()->current_store_id)->toBe($replacementId)
        ->and(Storage::disk('public')->exists("media/stores/{$replacementId}/product.png"))->toBeTrue()
        ->and(Storage::disk('public')->exists("media/stores/{$replacementId}/qris/qr.png"))->toBeTrue()
        ->and(Storage::disk('public')->exists("media/stores/{$replacementId}/profile/store-logo.png"))->toBeTrue()
        ->and(Storage::disk('public')->exists("media/stores/{$oldId}/product.png"))->toBeFalse()
        ->and(Storage::disk('local')->allFiles("payment-evidence/stores/{$oldId}"))->toBeEmpty()
        ->and(StoreLifecyclePurge::query()->where('store_id', $oldId)->where('action', 'report_reset')->value('status'))
        ->toBe('complete');

    $this->withHeaders(['X-Store-Id' => (string) $oldId])
        ->postJson('/api/v1/sync/push', ['changes' => []])
        ->assertForbidden();
});

it('fails closed when report reset cannot copy public catalogue media', function (): void {
    $oldId = (int) $this->store->id;
    Storage::disk('public')->put("media/stores/{$oldId}/image.png", 'image');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('allFiles')->with("media/stores/{$oldId}")->once()->andReturn(["media/stores/{$oldId}/image.png"]);
    $disk->shouldReceive('copy')->once()->andReturnFalse();
    $disk->shouldReceive('deleteDirectory')->withArgs(fn (string $path): bool => str_starts_with($path, 'media/stores/'))->andReturnTrue();
    Storage::shouldReceive('disk')->with('public')->andReturn($disk);

    expect(fn () => app(RotateStore::class)->handle(
        $this->store, $this->owner, 'report_reset', 'Permintaan reset laporan toko.', 'backup-owner-20261216', 'password',
    ))->toThrow(HttpException::class);

    expect($this->store->fresh()->archived_at)->toBeNull()
        ->and(Store::query()->count())->toBe(1)
        ->and(StoreLifecyclePurge::query()->count())->toBe(0);
});

it('hard resets to a new ID but permanently deletes only when another owner outlet remains', function (): void {
    $oldId = (int) $this->store->id;
    $product = webProduct($this->store, $this->owner);
    $this->actingAs($this->owner)->post(
        route('store.hard-reset'),
        ownerStoreLifecyclePayload($this->store, 'hard_reset'),
    )->assertRedirect(route('stores.select'));

    $replacementId = (int) $this->store->fresh()->replacement_store_id;
    expect($replacementId)->not->toBe($oldId)
        ->and(DB::table('products')->where('id', $product->id)->exists())->toBeFalse()
        ->and($this->store->fresh()->archived_at)->not->toBeNull();

    $replacement = Store::query()->findOrFail($replacementId);
    $this->withSession([
        'store_selection_required' => true,
        'selected_store_user_id' => (int) $this->owner->id,
        'selected_store_id' => $replacementId,
    ])->actingAs($this->owner->fresh())->delete(route('store.delete-permanent'), ownerStoreLifecyclePayload($replacement, 'delete'))
        ->assertStatus(422);
    expect(Store::query()->whereKey($replacementId)->exists())->toBeTrue();

    $second = Store::factory()->create(['owner_id' => $this->owner->id, 'name' => 'Outlet Kedua']);
    $this->owner->stores()->attach($second->id, ['role' => 'owner']);
    $this->owner->forceFill(['current_store_id' => $second->id])->save();
    $this->withSession([
        'store_selection_required' => true,
        'selected_store_user_id' => (int) $this->owner->id,
        'selected_store_id' => (int) $second->id,
    ])->actingAs($this->owner->fresh())->delete(
        route('store.delete-permanent'),
        ownerStoreLifecyclePayload($second, 'delete'),
    )->assertRedirect(route('stores.select'));

    expect(Store::query()->whereKey($second->id)->exists())->toBeFalse()
        ->and(User::query()->whereKey($this->owner->id)->exists())->toBeTrue()
        ->and($this->owner->fresh()->current_store_id)->toBe($replacementId);
});
