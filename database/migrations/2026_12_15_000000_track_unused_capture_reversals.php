<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_payment_captures', function (Blueprint $table) {
            $table->string('reversal_request_key', 36)->nullable();
            $table->string('reversal_refund_id', 191)->nullable();
            $table->string('reversal_status', 20)->nullable();
            $table->dateTime('reversal_started_at')->nullable();
            $table->dateTime('reversal_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stripe_payment_captures', fn (Blueprint $table) => $table->dropColumn([
            'reversal_request_key', 'reversal_refund_id', 'reversal_status', 'reversal_started_at', 'reversal_checked_at',
        ]));
    }
};
