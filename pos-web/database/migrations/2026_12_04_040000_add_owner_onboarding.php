<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // Existing accounts and accounts invited by an Owner stay usable.
            // Only public registration explicitly opts into pending onboarding.
            $table->string('onboarding_status', 16)->default('completed');
            $table->json('onboarding_data')->nullable();
        });

        Schema::create('business_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 80);
            $table->timestamps();
        });

        Schema::table('stores', function (Blueprint $table): void {
            $table->string('address', 500)->nullable();
            $table->string('phone', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['address', 'phone']);
        });
        Schema::dropIfExists('business_profiles');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['onboarding_status', 'onboarding_data']);
        });
    }
};
