<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_payment_evidence', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->uuid('sale_id');
            $table->foreignId('uploaded_by_user_id')->constrained('users');
            $table->string('origin_device', 191);
            $table->uuid('idempotency_key');
            $table->string('payment_method', 32);
            $table->unsignedBigInteger('amount');
            $table->string('merchant_reference', 191)->nullable();
            $table->string('file_path');
            $table->string('mime_type', 32);
            $table->unsignedInteger('bytes');
            $table->char('sha256', 64);
            $table->string('status', 16)->default('pending');
            $table->foreignId('verified_by_user_id')->nullable()->constrained('users');
            $table->timestamp('verified_at')->nullable();
            $table->text('verification_note')->nullable();
            $table->timestamps();
            $table->index(['store_id', 'sale_id']);
            $table->index(['store_id', 'status']);
            $table->unique(['store_id', 'uploaded_by_user_id', 'idempotency_key'], 'sale_evidence_retry_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_payment_evidence');
    }
};
