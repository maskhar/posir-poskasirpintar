<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Same UUID, tenant, epoch-millisecond and tombstone contract as existing sync tables. */
    private function syncColumns(Blueprint $table): void
    {
        $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
        $table->string('origin_device')->nullable();
        $table->unsignedBigInteger('created_at');
        $table->unsignedBigInteger('updated_at');
        $table->unsignedBigInteger('deleted_at')->nullable();
        $table->unsignedBigInteger('sync_version')->default(0);
        $table->index(['store_id', 'updated_at']);
    }

    public function up(): void
    {
        Schema::create('modifier_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->integer('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $this->syncColumns($table);
        });

        Schema::create('modifier_options', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('group_id')->index();
            $table->string('name', 120);
            $table->unsignedBigInteger('price_delta')->default(0);
            $table->integer('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $this->syncColumns($table);
        });

        Schema::create('product_modifier_groups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('product_id')->index();
            $table->uuid('modifier_group_id')->index();
            $table->boolean('required')->default(false);
            $table->unsignedTinyInteger('min_select')->default(0);
            $table->unsignedTinyInteger('max_select')->default(1);
            $table->integer('sort_order')->default(0);
            $this->syncColumns($table);
            $table->unique(['store_id', 'product_id', 'modifier_group_id'], 'product_modifier_group_unique');
        });

        // Existing sales stay readable. Zero extra charge and [] choices are
        // implied for rows created before product modifiers existed.
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->text('modifiers_snapshot')->nullable();
            $table->unsignedBigInteger('modifier_total_snapshot')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropColumn(['modifiers_snapshot', 'modifier_total_snapshot']);
        });
        Schema::dropIfExists('product_modifier_groups');
        Schema::dropIfExists('modifier_options');
        Schema::dropIfExists('modifier_groups');
    }
};
