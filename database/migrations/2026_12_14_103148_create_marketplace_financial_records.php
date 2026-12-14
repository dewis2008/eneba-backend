<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained();
            $table->string('provider', 32);
            $table->string('provider_payment_id', 191)->nullable();
            $table->char('request_key', 36)->unique();
            $table->string('status', 9)->default('pending');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['provider', 'provider_payment_id']);
            $table->unique(['id', 'order_id']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id');
            $table->foreignId('order_id');
            $table->string('provider_refund_id', 191)->nullable();
            $table->char('request_key', 36)->unique();
            $table->string('status', 9)->default('pending');
            $table->unsignedBigInteger('amount_minor');
            $table->string('reason')->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['payment_id', 'provider_refund_id']);
            $table->unique(['id', 'order_id']);
            // Require the refund and its payment to belong to the same order //
            $table->foreign(['payment_id', 'order_id'], 'refunds_payment_order_fk')
                ->references(['id', 'order_id'])->on('payments');
        });

        Schema::create('refund_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id');
            $table->foreignId('order_item_id');
            $table->foreignId('order_id');
            $table->foreignId('seller_id');
            $table->unsignedBigInteger('merchandise_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('buyer_fee_minor');
            $table->unsignedBigInteger('seller_debit_minor');
            $table->unsignedBigInteger('commission_reversal_minor');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['refund_id', 'order_item_id']);
            $table->unique(['id', 'seller_id']);
            // Keep refund items tied to the same order and the original seller //
            $table->foreign(['refund_id', 'order_id'], 'refund_items_refund_order_fk')
                ->references(['id', 'order_id'])->on('refunds');
            $table->foreign(['order_item_id', 'order_id', 'seller_id'], 'refund_items_order_item_order_seller_fk')
                ->references(['id', 'order_id', 'seller_id'])->on('order_items');
        });

        Schema::create('payment_disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained();
            $table->string('provider_dispute_id', 191);
            $table->string('status', 4);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->dateTime('opened_at');
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['payment_id', 'provider_dispute_id']);
        });

        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained();
            $table->string('provider', 32);
            $table->string('provider_account_id', 191);
            $table->string('provider_payout_id', 191)->nullable();
            $table->char('request_key', 36)->unique();
            $table->string('status', 10)->default('pending');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['provider', 'provider_account_id', 'provider_payout_id'], 'payouts_provider_account_payout_unique');
            $table->unique(['id', 'seller_id']);
        });

        // Deduplicate incoming events within each provider account //
        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->nullable()->constrained();
            $table->foreignId('payout_id')->nullable()->constrained();
            $table->string('provider', 32);
            $table->string('provider_account_ref', 191);
            $table->string('provider_event_id', 191);
            $table->string('event_type', 100);
            $table->string('status', 9)->default('received');
            $table->dateTime('processed_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique(['provider', 'provider_account_ref', 'provider_event_id'], 'payment_events_provider_account_event_unique');
        });

        Schema::create('seller_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained();
            $table->foreignId('seller_order_id')->nullable();
            $table->foreignId('refund_item_id')->nullable();
            $table->foreignId('dispute_id')->nullable()->constrained('payment_disputes');
            $table->foreignId('payout_id')->nullable();
            $table->string('kind', 20);
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('source_key', 191)->unique();
            $table->dateTime('available_at');
            $table->dateTime('created_at');

            $table->index(['seller_id', 'currency', 'available_at']);
            // Keep ledger links within the same seller account //
            $table->foreign(['seller_order_id', 'seller_id'], 'seller_ledger_entries_seller_order_seller_fk')
                ->references(['id', 'seller_id'])->on('seller_orders');
            $table->foreign(['refund_item_id', 'seller_id'], 'seller_ledger_entries_refund_item_seller_fk')
                ->references(['id', 'seller_id'])->on('refund_items');
            $table->foreign(['payout_id', 'seller_id'], 'seller_ledger_entries_payout_seller_fk')
                ->references(['id', 'seller_id'])->on('payouts');
        });

        DB::statement('ALTER TABLE payouts ADD CONSTRAINT payouts_amount_positive CHECK (amount_minor > 0)');
        DB::statement('ALTER TABLE payment_events ADD CONSTRAINT payment_events_one_target CHECK (payment_id IS NULL OR payout_id IS NULL)');
        DB::statement('ALTER TABLE seller_ledger_entries ADD CONSTRAINT seller_ledger_entries_amount_nonzero CHECK (amount_minor <> 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_ledger_entries');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('payouts');
        Schema::dropIfExists('payment_disputes');
        Schema::dropIfExists('refund_items');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payments');
    }
};
