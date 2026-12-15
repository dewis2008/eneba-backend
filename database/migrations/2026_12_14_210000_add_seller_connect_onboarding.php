<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Remember the original Stripe account creation key and when onboarding began //
        Schema::table('sellers', function (Blueprint $table) {
            $table->uuid('connect_request_key')->nullable()->unique();
            $table->dateTime('connect_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sellers', function (Blueprint $table) {
            $table->dropUnique(['connect_request_key']);
            $table->dropColumn(['connect_request_key', 'connect_started_at']);
        });
    }
};
