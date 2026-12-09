<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_lifecycle_purges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Intentionally no FK: audit/cleanup must survive physical store deletion.
            $table->unsignedBigInteger('store_id')->index();
            $table->unsignedBigInteger('actor_user_id');
            $table->unsignedBigInteger('replacement_store_id')->nullable();
            $table->string('store_name');
            $table->string('action', 32);
            $table->string('status', 32)->default('pending');
            $table->string('media_disk');
            $table->string('backup_reference');
            $table->text('reason');
            $table->text('cleanup_error')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_lifecycle_purges');
    }
};
