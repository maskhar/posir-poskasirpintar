<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_sync_previews', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->string('device_id', 191);
            $table->uuid('snapshot_id');
            $table->unsignedInteger('batch_index');
            $table->unsignedInteger('batch_count');
            $table->json('snapshot_entities');
            $table->json('batch_entities');
            $table->json('source');
            $table->string('provenance', 32);
            $table->boolean('owner_attested');
            $table->char('payload_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('committed_at')->nullable();
            $table->unsignedInteger('acked_count')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'store_id', 'snapshot_id', 'batch_index'], 'legacy_snapshot_batch_unique');
            $table->index(['snapshot_id', 'committed_at'], 'legacy_snapshot_completion_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_sync_previews');
    }
};
