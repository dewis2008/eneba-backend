<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Let unused captures keep their reconciliation reason and link each one to at most one reversal //
        Schema::table('stripe_payment_captures', function (Blueprint $table) {
            $table->unique(['id', 'payment_id', 'order_id'], 'stripe_captures_id_payment_order_unique');
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignId('stripe_payment_capture_id')->nullable()->unique();
            $table->index(['stripe_payment_capture_id', 'payment_id', 'order_id'], 'refunds_stripe_capture_payment_order_idx');
            $table->foreign(['stripe_payment_capture_id', 'payment_id', 'order_id'], 'refunds_stripe_capture_payment_order_fk')
                ->references(['id', 'payment_id', 'order_id'])->on('stripe_payment_captures');
        });
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropForeign('refunds_stripe_capture_payment_order_fk');
            $table->dropIndex('refunds_stripe_capture_payment_order_idx');
            $table->dropUnique(['stripe_payment_capture_id']);
            $table->dropColumn('stripe_payment_capture_id');
        });

        Schema::table('stripe_payment_captures', function (Blueprint $table) {
            $table->dropUnique('stripe_captures_id_payment_order_unique');
        });
    }
};
