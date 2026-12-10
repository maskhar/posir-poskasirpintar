<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_subscription_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('annual_price')->default(99000);
            $table->timestamps();
        });
        DB::table('platform_subscription_settings')->insert([
            'id' => 1, 'annual_price' => 99000,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Schema::create('owner_subscription_grants', function (Blueprint $table): void {
            $table->id();
            // No FK intentionally: retain entitlement history if an owner account is purged.
            $table->unsignedBigInteger('owner_user_id')->index();
            $table->unsignedInteger('slots');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 20)->default('active');
            $table->text('reason');
            $table->unsignedBigInteger('created_by_user_id')->index();
            $table->unsignedBigInteger('updated_by_user_id')->nullable()->index();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['owner_user_id', 'status', 'starts_at', 'ends_at'], 'owner_grants_active_lookup');
        });

        Schema::create('owner_subscription_audits', function (Blueprint $table): void {
            $table->id();
            // Append-only audit survives account/grant deletion; no foreign keys by design.
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->unsignedBigInteger('owner_user_id')->nullable()->index();
            $table->unsignedBigInteger('grant_id')->nullable()->index();
            $table->string('action', 40);
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->text('reason');
            $table->timestamp('occurred_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_subscription_audits');
        Schema::dropIfExists('owner_subscription_grants');
        Schema::dropIfExists('platform_subscription_settings');
    }
};
