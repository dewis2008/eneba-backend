<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Store a buyer-scoped request key and quote hash for safe order retries //
        Schema::table('orders', function (Blueprint $table) {
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->char('checkout_request_hash', 64)->nullable();
            $table->unique(['user_id', 'idempotency_key_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'idempotency_key_hash']);
            $table->dropColumn(['idempotency_key_hash', 'checkout_request_hash']);
        });
    }
};
