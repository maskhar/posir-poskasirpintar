<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            // Superadmin tenant hard-reset deletes sale/cashflow rows directly.
            // Database cascades refund history only as part of that explicit purge.
            $table->foreignUuid('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignUuid('cashflow_entry_id')->unique()->constrained('cashflow_entries')->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('method', 32);
            $table->text('reason');
            $table->uuid('idempotency_key');
            // Keep attribution snapshots when user lifecycle cleanup removes an account.
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name_snapshot');
            $table->string('actor_email_snapshot');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approver_name_snapshot')->nullable();
            $table->string('approver_email_snapshot')->nullable();
            $table->boolean('stock_restored')->default(false);
            $table->timestamp('refunded_at');
            $table->timestamps();

            $table->unique(['store_id', 'idempotency_key'], 'sale_refunds_store_idempotency_unique');
            $table->index(['store_id', 'sale_id', 'refunded_at'], 'sale_refunds_store_sale_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_refunds');
    }
};
