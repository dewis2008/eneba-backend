<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Persist webhook payloads for queue recovery and trace fulfilled orders to their confirming payment //
        Schema::table('payment_events', function (Blueprint $table) {
            $table->longText('payload')->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('confirmed_payment_id')->nullable();
            $table->index(['confirmed_payment_id', 'id'], 'orders_confirmed_payment_order_idx');
            $table->foreign(['confirmed_payment_id', 'id'], 'orders_confirmed_payment_fk')
                ->references(['id', 'order_id'])->on('payments');
        });

        // Record every provider capture by its unique PaymentIntent, including captures held for reconciliation //
        Schema::create('stripe_payment_captures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id');
            $table->foreignId('order_id');
            $table->foreignId('payment_event_id')->constrained();
            $table->string('stripe_intent_id', 191)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->dateTime('captured_at');
            $table->string('reconciliation_reason', 40)->nullable();
            $table->dateTime('created_at');

            $table->foreign(['payment_id', 'order_id'], 'stripe_captures_payment_order_fk')
                ->references(['id', 'order_id'])->on('payments');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_payment_captures');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign('orders_confirmed_payment_fk');
            $table->dropIndex('orders_confirmed_payment_order_idx');
            $table->dropColumn('confirmed_payment_id');
        });
        Schema::table('payment_events', fn (Blueprint $table) => $table->dropColumn('payload'));
    }
};
