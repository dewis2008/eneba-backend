<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Record provider session details and track closure independently from payment status //
        Schema::table('payments', function (Blueprint $table) {
            $table->string('checkout_session_id', 191)->nullable()->unique();
            $table->text('checkout_url')->nullable();
            $table->dateTime('checkout_closed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['checkout_session_id']);
            $table->dropColumn(['checkout_session_id', 'checkout_url', 'checkout_closed_at']);
        });
    }
};
