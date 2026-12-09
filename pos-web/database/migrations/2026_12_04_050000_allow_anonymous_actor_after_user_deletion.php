<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve another merchant's sales and evidence when their cashier
        // account is erased. Authenticated uploads still always set this ID.
        Schema::table('sale_payment_evidence', function (Blueprint $table): void {
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable()->change();
        });

        // Accepted envelopes in a different merchant's store must survive
        // deletion to preserve sync history; erase the deleted actor's ID.
        Schema::table('sync_accepted_envelopes', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('sale_payment_evidence')->whereNull('uploaded_by_user_id')->exists()
            || \Illuminate\Support\Facades\DB::table('sync_accepted_envelopes')->whereNull('actor_user_id')->exists()) {
            throw new RuntimeException('Cannot restore mandatory actor IDs after a permanent user deletion.');
        }

        Schema::table('sale_payment_evidence', function (Blueprint $table): void {
            $table->unsignedBigInteger('uploaded_by_user_id')->nullable(false)->change();
        });
        Schema::table('sync_accepted_envelopes', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_user_id')->nullable(false)->change();
        });
    }
};
