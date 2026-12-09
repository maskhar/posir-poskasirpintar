<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->string('owner_name')->nullable()->after('name');
            $table->string('logo_path')->nullable()->after('owner_name');
            $table->boolean('logo_configured')->default(false)->after('logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('stores', function (Blueprint $table): void {
            $table->dropColumn(['owner_name', 'logo_path', 'logo_configured']);
        });
    }
};
