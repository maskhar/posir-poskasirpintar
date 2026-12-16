<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_pos_idempotency', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->uuid('sale_id');
            $table->json('receipt_snapshot')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'user_id', 'idempotency_key'], 'web_pos_idempotency_unique');
            $table->index(['store_id', 'sale_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_pos_idempotency');
    }
};
