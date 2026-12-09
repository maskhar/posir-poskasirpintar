<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_lifecycle_purges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // No FK: manifest must survive deletion. No deleted names/emails.
            $table->unsignedBigInteger('actor_user_id');
            $table->char('subject_fingerprint', 64);
            $table->json('store_ids');
            $table->json('avatar_user_ids');
            $table->unsignedInteger('stores_deleted');
            $table->unsignedInteger('users_deleted');
            $table->string('media_disk');
            $table->string('backup_reference');
            $table->text('reason');
            $table->string('status', 16)->default('pending');
            $table->text('cleanup_error')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_lifecycle_purges');
    }
};
