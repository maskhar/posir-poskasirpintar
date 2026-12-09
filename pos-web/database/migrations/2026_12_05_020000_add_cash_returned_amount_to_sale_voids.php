<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_voids', function (Blueprint $table): void {
            $table->unsignedBigInteger('cash_returned_amount')->default(0)->after('approval_method');
        });

        Schema::table('sale_void_approval_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('cash_returned_amount')->default(0)->after('reason');
        });

        Schema::table('store_pos_settings', function (Blueprint $table): void {
            $table->string('receipt_logo_path')->nullable()->after('qris_image_path');
        });
    }

    public function down(): void
    {
        Schema::table('sale_void_approval_requests', fn (Blueprint $table) => $table->dropColumn('cash_returned_amount'));
        Schema::table('sale_voids', fn (Blueprint $table) => $table->dropColumn('cash_returned_amount'));
        Schema::table('store_pos_settings', fn (Blueprint $table) => $table->dropColumn('receipt_logo_path'));
    }
};
