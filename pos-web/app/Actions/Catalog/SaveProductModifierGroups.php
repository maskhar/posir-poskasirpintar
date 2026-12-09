<?php

namespace App\Actions\Catalog;

use App\Actions\Sync\WriteEntity;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\ProductModifierGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Replace a product's reusable modifier assignments via sync-aware writes. */
class SaveProductModifierGroups
{
    public function __construct(private readonly WriteEntity $writer) {}

    /** @param list<array{modifier_group_id:string,required:bool,min_select:int,max_select:int,sort_order?:int}> $usages */
    public function handle(string $productId, array $usages): void
    {
        DB::transaction(function () use ($productId, $usages): void {
            $allExisting = ProductModifierGroup::query()->where('product_id', $productId)
                ->get()->keyBy('modifier_group_id');
            $existing = $allExisting->filter(fn (ProductModifierGroup $mapping) => $mapping->deleted_at === null);
            $retained = [];

            foreach ($usages as $index => $usage) {
                $group = ModifierGroup::query()->where('active', true)
                    ->whereNull('deleted_at')->whereKey($usage['modifier_group_id'])->first();
                if (! $group) {
                    throw ValidationException::withMessages([
                        "modifier_group_usages.$index.modifier_group_id" => 'Kelompok opsi tidak aktif atau bukan milik toko ini.',
                    ]);
                }

                $optionsCount = ModifierOption::query()->where('group_id', $group->id)
                    ->where('active', true)->whereNull('deleted_at')->count();
                $required = (bool) $usage['required'];
                $minimum = (int) $usage['min_select'];
                $maximum = (int) $usage['max_select'];
                // Older installed APKs do not know modifier selection. Keep
                // required groups disabled until the mobile rollout is ready.
                if ($required && ! config('sync.required_modifiers_enabled', false)) {
                    throw ValidationException::withMessages([
                        "modifier_group_usages.$index.required" => 'Pilihan wajib belum tersedia sebelum APK baru dirilis.',
                    ]);
                }
                if ($minimum > $maximum || $maximum > $optionsCount
                    || ($required && $minimum < 1) || (! $required && $minimum !== 0)) {
                    throw ValidationException::withMessages([
                        "modifier_group_usages.$index.max_select" => 'Batas pilihan harus cocok dengan opsi aktif; pilihan wajib minimal satu, pilihan opsional minimal nol.',
                    ]);
                }

                /** @var ProductModifierGroup|null $previous */
                $previous = $allExisting->get($group->id);
                $mappingId = $this->writer->upsert('product_modifier_groups', [
                    'product_id' => $productId,
                    'modifier_group_id' => $group->id,
                    'required' => (int) $required,
                    'min_select' => $minimum,
                    'max_select' => $maximum,
                    'sort_order' => (int) ($usage['sort_order'] ?? $index),
                    'deleted_at' => null,
                ], $previous?->id);
                $retained[] = $mappingId;
            }

            $existing->reject(fn (ProductModifierGroup $mapping) => in_array($mapping->id, $retained, true))
                ->each(fn (ProductModifierGroup $mapping) => $this->writer->delete('product_modifier_groups', $mapping->id));
        });
    }
}
