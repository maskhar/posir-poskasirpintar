<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_lifecycle_purges', function (Blueprint $table): void {
            $table->json('attendance_photo_directories')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_lifecycle_purges', function (Blueprint $table): void {
            $table->dropColumn('attendance_photo_directories');
        });
    }
};
