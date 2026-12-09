<?php

namespace App\Http\Controllers\Web;

use App\Actions\Catalog\SaveModifierGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\ModifierGroupRequest;
use App\Models\ModifierGroup;
use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProductModifierController extends Controller
{
    public function index(): Response
    {
        $this->authorize('viewAny', Product::class);

        $groups = ModifierGroup::query()->whereNull('deleted_at')
            ->with(['options' => fn ($query) => $query->whereNull('deleted_at')
                ->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (ModifierGroup $group) => [
                'id' => $group->id,
                'name' => $group->name,
                'active' => (bool) $group->active,
                'sort_order' => $group->sort_order,
                'options' => $group->options->map(fn ($option) => [
                    'id' => $option->id,
                    'name' => $option->name,
                    'price_delta' => (int) $option->price_delta,
                    'active' => (bool) $option->active,
                    'sort_order' => $option->sort_order,
                ])->values(),
            ])->values();

        return Inertia::render('Products/ModifierGroups', ['modifierGroups' => $groups]);
    }

    public function store(ModifierGroupRequest $request, SaveModifierGroup $action): RedirectResponse
    {
        $this->authorize('viewAny', Product::class);
        $action->handle($request->validated());

        return to_route('modifier-groups.index')->with('success', 'Kelompok opsi ditambahkan.');
    }

    public function update(ModifierGroupRequest $request, ModifierGroup $modifierGroup, SaveModifierGroup $action): RedirectResponse
    {
        $this->authorize('viewAny', Product::class);
        $action->handle($request->validated(), $modifierGroup);

        return to_route('modifier-groups.index')->with('success', 'Kelompok opsi diperbarui.');
    }

    public function destroy(ModifierGroup $modifierGroup, SaveModifierGroup $action): RedirectResponse
    {
        $this->authorize('viewAny', Product::class);
        $action->delete($modifierGroup);

        return to_route('modifier-groups.index')->with('success', 'Kelompok opsi dihapus.');
    }
}
