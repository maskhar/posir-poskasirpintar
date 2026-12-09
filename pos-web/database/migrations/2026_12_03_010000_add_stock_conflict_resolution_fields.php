<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cashier_stock_conflicts', 'resolved_at')) {
            Schema::table('cashier_stock_conflicts', function (Blueprint $table): void {
                $table->unsignedBigInteger('resolved_at')->nullable();
            });
        }

        if (! Schema::hasColumn('cashier_stock_conflicts', 'resolved_by_user_id')) {
            Schema::table('cashier_stock_conflicts', function (Blueprint $table): void {
                $table->unsignedBigInteger('resolved_by_user_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('cashier_stock_conflicts', 'resolution_note')) {
            Schema::table('cashier_stock_conflicts', function (Blueprint $table): void {
                $table->text('resolution_note')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('cashier_stock_conflicts', function (Blueprint $table): void {
            foreach (['resolved_at', 'resolved_by_user_id', 'resolution_note'] as $column) {
                if (Schema::hasColumn('cashier_stock_conflicts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
