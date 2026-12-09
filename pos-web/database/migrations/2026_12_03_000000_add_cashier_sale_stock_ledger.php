<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'sale_items', 'cashier_sessions', 'cashflow_entries'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                // Attribution is server-managed; historical rows intentionally remain null.
                $blueprint->unsignedBigInteger('created_by_user_id')->nullable()->index();
            });
        }

        Schema::create('cashier_sale_stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->uuid('sale_id');
            $table->uuid('product_id');
            $table->unsignedInteger('qty');
            $table->unsignedBigInteger('applied_at');
            $table->unique(['store_id', 'sale_id', 'product_id'], 'cashier_sale_stock_unique');
        });

        // Preserve completed sales when a product disappeared while a device
        // was offline. No cross-store stock is ever debited; Owner gets a
        // durable reconciliation warning instead.
        Schema::create('cashier_stock_conflicts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->uuid('sale_id');
            $table->uuid('sale_item_id');
            $table->uuid('product_id')->nullable();
            $table->string('product_name');
            $table->string('reason', 40);
            $table->unsignedInteger('qty');
            $table->string('sale_number');
            $table->unsignedBigInteger('recorded_at');
            $table->unsignedBigInteger('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by_user_id')->nullable()->index();
            $table->text('resolution_note')->nullable();
            $table->unique(['store_id', 'sale_item_id'], 'cashier_stock_conflicts_item_unique');
        });

        // A lost HTTP response must not make an evolved Open Bill retry look
        // like a forbidden edit. Record accepted cashier envelopes atomically
        // with their entity write and stock movement.
        Schema::create('sync_accepted_envelopes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->unsignedBigInteger('actor_user_id');
            $table->string('envelope_id', 191);
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('accepted_at');
            $table->unique(['store_id', 'actor_user_id', 'envelope_id'], 'sync_accepted_envelopes_unique');
            $table->index('accepted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_accepted_envelopes');
        Schema::dropIfExists('cashier_stock_conflicts');
        Schema::dropIfExists('cashier_sale_stock_movements');

        foreach (['sales', 'sale_items', 'cashier_sessions', 'cashflow_entries'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->dropIndex($table.'_created_by_user_id_index');
                $blueprint->dropColumn('created_by_user_id');
            });
        }
    }
};
