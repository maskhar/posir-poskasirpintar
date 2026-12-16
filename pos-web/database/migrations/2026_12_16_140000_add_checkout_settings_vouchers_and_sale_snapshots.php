<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_pos_settings', function (Blueprint $table): void {
            $table->json('checkout_settings')->nullable();
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->string('discount_mode', 16)->default('amount');
            $table->unsignedBigInteger('discount_value')->default(0);
            $table->string('voucher_code', 64)->nullable();
            $table->unsignedBigInteger('voucher_discount')->default(0);
            $table->string('tax_type', 16)->nullable();
            $table->unsignedInteger('tax_rate_bps')->default(0);
            $table->integer('rounding_amount')->default(0);
        });

        Schema::create('discount_vouchers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('discount_type', 16);
            $table->unsignedBigInteger('discount_value');
            $table->unsignedBigInteger('min_subtotal')->default(0);
            $table->unsignedBigInteger('max_discount')->nullable();
            $table->unsignedBigInteger('starts_at')->nullable();
            $table->unsignedBigInteger('ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'code']);
            $table->index(['store_id', 'active', 'starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_vouchers');
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn([
            'discount_mode', 'discount_value', 'voucher_code', 'voucher_discount',
            'tax_type', 'tax_rate_bps', 'rounding_amount',
        ]));
        Schema::table('store_pos_settings', fn (Blueprint $table) => $table->dropColumn('checkout_settings'));
    }
};
