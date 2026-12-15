<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Track the refund request identity, provider submission time, and allocations used for retries //
        Schema::table('refunds', function (Blueprint $table) {
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->dateTime('submission_started_at')->nullable();
            $table->unique(['payment_id', 'idempotency_key_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropUnique(['payment_id', 'idempotency_key_hash']);
            $table->dropColumn(['idempotency_key_hash', 'request_hash', 'submission_started_at']);
        });
    }
};
