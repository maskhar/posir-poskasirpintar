<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_admin_activities', function (Blueprint $table): void {
            $table->id();
            // No FK: retain the audit record if the actor account is later removed.
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->string('activity_type', 20)->default('mutation');
            $table->string('route_name', 120);
            $table->string('http_method', 10);
            $table->string('subject_type', 64)->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->unsignedSmallInteger('response_status');
            $table->timestamp('occurred_at')->useCurrent();
            $table->index(['occurred_at', 'id'], 'platform_admin_activity_recent');
            $table->index(['route_name', 'occurred_at'], 'platform_admin_activity_route_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_admin_activities');
    }
};
