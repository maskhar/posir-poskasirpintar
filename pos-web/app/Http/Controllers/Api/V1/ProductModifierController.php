<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Catalog\SaveModifierGroup;
use App\Http\Controllers\Controller;
use App\Http\Requests\ModifierGroupRequest;
use App\Models\ModifierGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Patch;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;

#[Prefix('api/v1')]
#[Middleware(['auth:sanctum', 'active_user', 'onboarding_complete', 'store', 'permission:catalog.manage'])]
class ProductModifierController extends Controller
{
    #[Get('modifier-groups')]
    public function index(): JsonResponse
    {
        return response()->json(['modifier_groups' => $this->groups()]);
    }

    #[Post('modifier-groups')]
    public function store(ModifierGroupRequest $request, SaveModifierGroup $action): JsonResponse
    {
        $group = $action->handle($request->validated());

        return response()->json(['modifier_group' => $this->serialize($group)], 201);
    }

    #[Patch('modifier-groups/{modifierGroup}')]
    public function update(ModifierGroupRequest $request, ModifierGroup $modifierGroup, SaveModifierGroup $action): JsonResponse
    {
        $group = $action->handle($request->validated(), $modifierGroup);

        return response()->json(['modifier_group' => $this->serialize($group)]);
    }

    #[Delete('modifier-groups/{modifierGroup}')]
    public function destroy(ModifierGroup $modifierGroup, SaveModifierGroup $action): JsonResponse
    {
        $action->delete($modifierGroup);

        return response()->json(['deleted' => true]);
    }

    /** @return array<int,array<string,mixed>> */
    private function groups(): array
    {
        return ModifierGroup::query()->where('active', true)->whereNull('deleted_at')
            ->with(['options' => fn ($query) => $query->where('active', true)->whereNull('deleted_at')
                ->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (ModifierGroup $group) => $this->serialize($group))->all();
    }

    /** @return array<string,mixed> */
    private function serialize(ModifierGroup $group): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'sort_order' => $group->sort_order,
            'active' => (bool) $group->active,
            'options' => $group->options->map(fn ($option) => [
                'id' => $option->id,
                'name' => $option->name,
                'price_delta' => (int) $option->price_delta,
                'sort_order' => (int) $option->sort_order,
                'active' => (bool) $option->active,
            ])->values()->all(),
        ];
    }
}
