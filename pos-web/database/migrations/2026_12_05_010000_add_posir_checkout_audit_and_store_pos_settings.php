<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->string('customer_name', 160)->nullable()->after('open_bill_label');
            $table->text('void_reason')->nullable();
            $table->unsignedBigInteger('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by_user_id')->nullable();
            $table->string('voided_by_name_snapshot')->nullable();
            $table->unsignedBigInteger('void_approved_by_user_id')->nullable();
            $table->string('void_approver_name_snapshot')->nullable();
            $table->string('void_approval_method', 32)->nullable();
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->string('origin', 16)->default('catalog')->after('product_id');
        });

        Schema::create('sale_voids', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUuid('sale_id')->unique()->constrained('sales')->cascadeOnDelete();
            $table->text('reason');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name_snapshot');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approver_name_snapshot');
            $table->string('approval_method', 32);
            $table->timestamp('voided_at');
            $table->timestamps();
            $table->index(['store_id', 'voided_at']);
        });

        Schema::create('sale_void_approval_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignUuid('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requester_name_snapshot');
            $table->text('reason');
            $table->string('status', 16)->default('pending');
            $table->uuid('idempotency_key');
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approver_name_snapshot')->nullable();
            $table->foreignUuid('void_id')->nullable()->unique()->constrained('sale_voids')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'idempotency_key'], 'sale_void_request_idempotency_unique');
            $table->index(['store_id', 'status', 'created_at']);
        });

        Schema::create('store_pos_settings', function (Blueprint $table): void {
            $table->foreignId('store_id')->primary()->constrained('stores')->cascadeOnDelete();
            $table->json('receipt_settings')->nullable();
            $table->text('qris_payload')->nullable();
            $table->string('qris_image_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_pos_settings');
        Schema::dropIfExists('sale_void_approval_requests');
        Schema::dropIfExists('sale_voids');
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn('origin'));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn([
            'customer_name', 'void_reason', 'voided_at', 'voided_by_user_id',
            'voided_by_name_snapshot', 'void_approved_by_user_id',
            'void_approver_name_snapshot', 'void_approval_method',
        ]));
    }
};
