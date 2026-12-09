<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $orphanChecks = [
            'modifier_options.group_id' => DB::table('modifier_options as child')
                ->leftJoin('modifier_groups as parent', 'parent.id', '=', 'child.group_id')
                ->whereNull('parent.id')->exists(),
            'product_modifier_groups.product_id' => DB::table('product_modifier_groups as child')
                ->leftJoin('products as parent', 'parent.id', '=', 'child.product_id')
                ->whereNull('parent.id')->exists(),
            'product_modifier_groups.modifier_group_id' => DB::table('product_modifier_groups as child')
                ->leftJoin('modifier_groups as parent', 'parent.id', '=', 'child.modifier_group_id')
                ->whereNull('parent.id')->exists(),
        ];
        $orphans = array_keys(array_filter($orphanChecks));

        if ($orphans !== []) {
            throw new RuntimeException(
                'Cannot add modifier relation constraints; orphan rows exist in: '.implode(', ', $orphans),
            );
        }

        Schema::table('modifier_options', function (Blueprint $table): void {
            $table->foreign('group_id', 'modifier_options_group_id_fk')
                ->references('id')->on('modifier_groups')->cascadeOnDelete();
        });

        Schema::table('product_modifier_groups', function (Blueprint $table): void {
            $table->foreign('product_id', 'product_modifier_groups_product_id_fk')
                ->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('modifier_group_id', 'product_modifier_groups_modifier_group_id_fk')
                ->references('id')->on('modifier_groups')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('product_modifier_groups', function (Blueprint $table): void {
            $table->dropForeign('product_modifier_groups_product_id_fk');
            $table->dropForeign('product_modifier_groups_modifier_group_id_fk');
        });

        Schema::table('modifier_options', function (Blueprint $table): void {
            $table->dropForeign('modifier_options_group_id_fk');
        });
    }
};
