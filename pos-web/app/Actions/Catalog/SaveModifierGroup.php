<?php

namespace App\Actions\Catalog;

use App\Actions\Sync\WriteEntity;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ProductModifierGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Save a reusable option group and its stable, syncable option IDs. */
class SaveModifierGroup
{
    public function __construct(private readonly WriteEntity $writer) {}

    /**
     * @param  array{name:string,sort_order?:int,active?:bool,options:list<array{id?:string|null,name:string,price_delta:int,sort_order?:int,active?:bool}>}  $data
     */
    public function handle(array $data, ?ModifierGroup $group = null): ModifierGroup
    {
        return DB::transaction(function () use ($data, $group): ModifierGroup {
            $activeOptionCount = collect($data['options'])
                ->filter(fn (array $option) => (bool) ($option['active'] ?? true))->count();
            $invalidUse = ProductModifierGroup::query()
                ->where('modifier_group_id', $group?->id)
                ->whereNull('deleted_at')
                ->where(function ($query) use ($activeOptionCount): void {
                    $query->where('max_select', '>', $activeOptionCount)
                        ->orWhere('min_select', '>', $activeOptionCount);
                })->exists();

            if ($invalidUse) {
                throw ValidationException::withMessages([
                    'options' => 'Pilihan aktif tidak boleh lebih sedikit daripada batas pilihan pada produk yang memakai kelompok ini.',
                ]);
            }

            $groupId = $this->writer->upsert('modifier_groups', [
                'name' => trim($data['name']),
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'active' => (int) ($data['active'] ?? true),
            ], $group?->id);

            $retainedIds = [];
            foreach ($data['options'] as $index => $option) {
                $optionId = $option['id'] ?? null;
                if ($optionId !== null) {
                    $existing = ModifierOption::query()
                        ->where('group_id', $groupId)
                        ->whereNull('deleted_at')
                        ->whereKey($optionId)
                        ->first();
                    if (! $existing) {
                        throw ValidationException::withMessages([
                            "options.$index.id" => 'Opsi tidak ditemukan pada kelompok ini.',
                        ]);
                    }
                }

                $optionId = $this->writer->upsert('modifier_options', [
                    'group_id' => $groupId,
                    'name' => trim($option['name']),
                    'price_delta' => (int) $option['price_delta'],
                    'sort_order' => (int) ($option['sort_order'] ?? $index),
                    'active' => (int) ($option['active'] ?? true),
                ], $optionId);
                $retainedIds[] = $optionId;
            }

            if ($group !== null) {
                ModifierOption::query()->where('group_id', $groupId)
                    ->whereNull('deleted_at')->whereNotIn('id', $retainedIds)
                    ->pluck('id')->each(fn (string $id) => $this->writer->delete('modifier_options', $id));
            }

            return ModifierGroup::query()->with(['options' => fn ($query) => $query->whereNull('deleted_at')])
                ->findOrFail($groupId);
        });
    }

    public function delete(ModifierGroup $group): void
    {
        DB::transaction(function () use ($group): void {
            if (ProductModifierGroup::query()->where('modifier_group_id', $group->id)
                ->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages([
                    'group' => 'Lepaskan kelompok ini dari semua produk sebelum menghapusnya.',
                ]);
            }

            ModifierOption::query()->where('group_id', $group->id)->whereNull('deleted_at')
                ->pluck('id')->each(fn (string $id) => $this->writer->delete('modifier_options', $id));
            $this->writer->delete('modifier_groups', $group->id);
        });
    }
}
