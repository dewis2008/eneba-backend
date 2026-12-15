<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Record submission and provider lookup state for financial recovery jobs //
        Schema::table('payments', function (Blueprint $table) {
            $table->dateTime('checkout_submission_started_at')->nullable();
        });

        foreach (['payments', 'refunds', 'payouts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dateTime('provider_checked_at')->nullable();
                $table->string('provider_recovery_status', 20)->nullable();
                $table->index(['status', 'provider_checked_at'], 'provider_recovery_scan');
            });
        }

        Schema::table('payment_events', function (Blueprint $table) {
            $table->index(['status', 'created_at'], 'received_event_scan');
        });
    }

    public function down(): void
    {
        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropIndex('received_event_scan');
        });

        foreach (['payments', 'refunds', 'payouts'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex('provider_recovery_scan');
                $table->dropColumn(['provider_checked_at', 'provider_recovery_status']);
            });
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('checkout_submission_started_at');
        });
    }
};
