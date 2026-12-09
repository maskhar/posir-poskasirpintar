<?php

use App\Actions\Sync\WriteEntity;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ProductModifierGroup;
use App\Support\StoreContext;

beforeEach(function (): void {
    $this->store = makeStore();
    StoreContext::set($this->store);
    $this->owner = makeMember($this->store, 'owner');
    $this->product = webProduct($this->store, $this->owner);

    StoreContext::set($this->store);
    $this->writer = app(WriteEntity::class);
    $this->groupId = $this->writer->upsert('modifier_groups', ['name' => 'Level', 'active' => 1]);
    $this->optionId = $this->writer->upsert('modifier_options', [
        'group_id' => $this->groupId,
        'name' => 'Pedas',
        'price_delta' => 1000,
        'active' => 1,
    ]);
    $this->mappingId = $this->writer->upsert('product_modifier_groups', [
        'product_id' => $this->product->id,
        'modifier_group_id' => $this->groupId,
        'required' => 0,
        'min_select' => 0,
        'max_select' => 1,
    ]);
});

it('tombstones product modifier assignments when product is deleted', function (): void {
    $mapping = ProductModifierGroup::query()->findOrFail($this->mappingId);
    $previousUpdatedAt = (int) $mapping->updated_at;
    $mapping->updated_at = $previousUpdatedAt + 10000;
    $mapping->save();

    StoreContext::set($this->store);
    $this->writer->delete('products', $this->product->id);

    $deleted = ProductModifierGroup::query()->findOrFail($this->mappingId);
    expect($deleted->deleted_at)->not->toBeNull()
        ->and((int) $deleted->updated_at)->toBe($previousUpdatedAt + 10001);
});

it('tombstones modifier options and product assignments when a group is deleted', function (): void {
    StoreContext::set($this->store);
    $this->writer->delete('modifier_groups', $this->groupId);

    expect(ModifierGroup::query()->findOrFail($this->groupId)->deleted_at)->not->toBeNull()
        ->and(ModifierOption::query()->findOrFail($this->optionId)->deleted_at)->not->toBeNull()
        ->and(ProductModifierGroup::query()->findOrFail($this->mappingId)->deleted_at)->not->toBeNull();
});

it('cascades child relations when a parent row is physically purged', function (): void {
    ProductModifierGroup::withoutGlobalScopes()->whereKey($this->mappingId)->delete();
    $this->assertDatabaseMissing('product_modifier_groups', ['id' => $this->mappingId]);

    ModifierOption::withoutGlobalScopes()->whereKey($this->optionId)->delete();
    ModifierGroup::withoutGlobalScopes()->whereKey($this->groupId)->delete();
    $this->assertDatabaseMissing('modifier_groups', ['id' => $this->groupId]);
});

