<?php

use App\Actions\Sync\WriteEntity;
use App\Models\ProductModifierGroup;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->store = makeStore();
    $this->owner = makeMember($this->store, 'owner');
    \App\Support\StoreContext::set($this->store);

    $writer = app(WriteEntity::class);
    $this->groupId = $writer->upsert('modifier_groups', ['name' => 'Level', 'active' => 1]);
    $writer->upsert('modifier_options', [
        'group_id' => $this->groupId, 'name' => 'Pedas', 'price_delta' => 0, 'active' => 1,
    ]);
});

function requiredModifierProductPayload(string $groupId): array
{
    return [
        'name' => 'Nasi Goreng', 'price' => 20000,
        'modifier_group_usages' => [[
            'modifier_group_id' => $groupId, 'required' => true,
            'min_select' => 1, 'max_select' => 1, 'sort_order' => 0,
        ]],
    ];
}

it('hides the required modifier control and rejects required assignments while the compatibility gate is off', function () {
    config()->set('sync.required_modifiers_enabled', false);

    $this->actingAs($this->owner)->get(route('products.create'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Products/Form')->where('requiredModifiersEnabled', false));

    $this->actingAs($this->owner)->post(route('products.store'), requiredModifierProductPayload($this->groupId))
        ->assertSessionHasErrors('modifier_group_usages.0.required');

    expect(ProductModifierGroup::query()->where('modifier_group_id', $this->groupId)->exists())->toBeFalse();
});

it('allows required modifier assignments only after the compatibility gate is enabled', function () {
    config()->set('sync.required_modifiers_enabled', true);

    $this->actingAs($this->owner)->get(route('products.create'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Products/Form')->where('requiredModifiersEnabled', true));

    $this->actingAs($this->owner)->post(route('products.store'), requiredModifierProductPayload($this->groupId))
        ->assertRedirect(route('products.index'));

    $usage = ProductModifierGroup::query()->where('modifier_group_id', $this->groupId)->firstOrFail();
    expect((bool) $usage->required)->toBeTrue()
        ->and((int) $usage->min_select)->toBe(1)
        ->and((int) $usage->max_select)->toBe(1);

    $this->actingAs($this->owner)->get(route('products.edit', $usage->product_id))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Products/Form')->where('requiredModifiersEnabled', true)
            ->where('productModifierGroups.0.required', true));
});
