<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->decimal('attendance_latitude', 10, 7)->nullable();
            $table->decimal('attendance_longitude', 10, 7)->nullable();
            $table->unsignedSmallInteger('attendance_radius_m')->default(100);
        });

        Schema::create('attendance_records', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('employee_name_snapshot', 120);
            $table->string('role_snapshot', 24);
            $table->date('work_date');

            $table->unsignedBigInteger('check_in_at')->nullable();
            $table->decimal('check_in_latitude', 10, 7)->nullable();
            $table->decimal('check_in_longitude', 10, 7)->nullable();
            $table->decimal('check_in_accuracy_m', 8, 2)->nullable();
            $table->decimal('check_in_distance_m', 9, 2)->nullable();
            $table->string('check_in_verification_status', 32)->nullable();
            $table->unsignedBigInteger('check_in_device_recorded_at')->nullable();
            $table->uuid('check_in_idempotency_key')->nullable();
            $table->char('check_in_request_hash', 64)->nullable();
            $table->string('check_in_photo_path')->nullable();
            $table->char('check_in_photo_sha256', 64)->nullable();

            $table->unsignedBigInteger('check_out_at')->nullable();
            $table->decimal('check_out_latitude', 10, 7)->nullable();
            $table->decimal('check_out_longitude', 10, 7)->nullable();
            $table->decimal('check_out_accuracy_m', 8, 2)->nullable();
            $table->decimal('check_out_distance_m', 9, 2)->nullable();
            $table->string('check_out_verification_status', 32)->nullable();
            $table->unsignedBigInteger('check_out_device_recorded_at')->nullable();
            $table->uuid('check_out_idempotency_key')->nullable();
            $table->char('check_out_request_hash', 64)->nullable();
            $table->string('check_out_photo_path')->nullable();
            $table->char('check_out_photo_sha256', 64)->nullable();

            $table->timestamps();
            $table->index(['store_id', 'work_date']);
            $table->index(['store_id', 'user_id', 'work_date']);
            $table->unique(['store_id', 'user_id', 'work_date'], 'attendance_one_shift_per_day');
            $table->unique(['store_id', 'user_id', 'check_in_idempotency_key'], 'attendance_checkin_idempotency_unique');
            $table->unique(['store_id', 'user_id', 'check_out_idempotency_key'], 'attendance_checkout_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_records');

        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['attendance_latitude', 'attendance_longitude', 'attendance_radius_m']);
        });
    }
};
