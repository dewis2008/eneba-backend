<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Persist provider observations and the pending refund IDs that affect settlement //
        Schema::table('payment_disputes', function (Blueprint $table) {
            $table->string('stripe_intent_id', 191)->nullable();
            $table->string('provider_status', 32)->nullable();
            $table->char('currency', 3)->nullable();
            $table->char('fee_currency', 3)->nullable();
            $table->dateTime('provider_observed_at')->nullable();
            $table->boolean('needs_reconciliation')->default(false)->index();
            $table->json('overlap_refund_ids')->nullable();
        });

        // Track active transfer holds per seller and dispute //
        Schema::create('seller_transfer_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained();
            $table->foreignId('payment_dispute_id')->constrained();
            $table->dateTime('released_at')->nullable();
            $table->timestamps();

            $table->unique(['seller_id', 'payment_dispute_id']);
            $table->index(['seller_id', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_transfer_holds');

        Schema::table('payment_disputes', function (Blueprint $table) {
            $table->dropIndex(['needs_reconciliation']);
            $table->dropColumn([
                'stripe_intent_id', 'provider_status', 'currency', 'fee_currency', 'provider_observed_at',
                'needs_reconciliation', 'overlap_refund_ids',
            ]);
        });
    }
};
