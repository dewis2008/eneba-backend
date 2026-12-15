<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fresh installs already have the buyer schema. This upgrades the prior full schema.
        if (Schema::hasTable('refunds') && ! Schema::hasColumns('refunds', ['stripe_payment_capture_id', 'provider_checked_at'])) {
            throw new RuntimeException('Apply the previous release migrations before upgrading the marketplace schema.');
        }

        if (Schema::hasColumn('refunds', 'stripe_payment_capture_id')) {
            $this->ensureLegacyReversalColumnsExist();

            DB::statement('UPDATE stripe_payment_captures AS captures
                JOIN refunds ON refunds.stripe_payment_capture_id = captures.id
                SET captures.reversal_request_key = refunds.request_key,
                    captures.reversal_refund_id = refunds.provider_refund_id,
                    captures.reversal_status = refunds.status,
                    captures.reversal_started_at = refunds.submission_started_at,
                    captures.reversal_checked_at = refunds.provider_checked_at');
        }

        foreach (['financial_audits', 'seller_ledger_entries', 'seller_transfer_holds', 'payment_disputes', 'refund_items', 'refunds'] as $table) {
            Schema::dropIfExists($table);
        }

        if (Schema::hasColumn('payment_events', 'payout_id')) {
            DB::statement('ALTER TABLE payment_events DROP CHECK payment_events_one_target');
            Schema::table('payment_events', fn (Blueprint $table) => $table->dropForeign(['payout_id']));
            Schema::table('payment_events', fn (Blueprint $table) => $table->dropColumn('payout_id'));
        }
        Schema::dropIfExists('payouts');

        if (Schema::hasColumn('payment_events', 'provider_account_ref')) {
            // Connected-account events never reference the buyer capture records.
            DB::table('payment_events')->where('provider_account_ref', '!=', 'platform')->delete();
            Schema::table('payment_events', function (Blueprint $table) {
                $table->dropUnique('payment_events_provider_account_event_unique');
                $table->dropColumn('provider_account_ref');
                $table->unique(['provider', 'provider_event_id']);
            });
        }

        if (Schema::hasColumn('order_items', 'commission_minor')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropUnique(['id', 'order_id', 'seller_id']);
                $table->dropColumn(['discount_minor', 'tax_minor', 'buyer_fee_minor', 'commission_minor', 'seller_proceeds_minor']);
            });
        }

        if (Schema::hasColumn('sellers', 'owner_user_id')) {
            Schema::table('sellers', function (Blueprint $table) {
                $table->dropForeign(['owner_user_id']);
                $table->dropUnique(['payout_provider', 'provider_account_id']);
                $table->dropUnique(['connect_request_key']);
                $table->dropColumn(['owner_user_id', 'payout_provider', 'provider_account_id', 'connect_request_key', 'connect_started_at']);
            });
        }

        if (Schema::hasColumn('users', 'is_admin')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_admin'));
        }

        if (Schema::hasTable('stripe_payment_captures')
            && Schema::hasIndex('stripe_payment_captures', 'stripe_captures_id_payment_order_unique')) {
            Schema::table('stripe_payment_captures', fn (Blueprint $table) => $table->dropUnique('stripe_captures_id_payment_order_unique'));
        }
    }

    public function down(): void
    {
        if (DB::table('migrations')->where('migration', '2026_12_14_190001_link_unused_capture_refunds')->exists()) {
            throw new RuntimeException('Restore the database backup to roll back the legacy marketplace upgrade.');
        }
    }

    private function ensureLegacyReversalColumnsExist(): void
    {
        if (! Schema::hasColumn('stripe_payment_captures', 'reversal_request_key')) {
            Schema::table('stripe_payment_captures', function (Blueprint $table) {
                $table->string('reversal_request_key', 36)->nullable();
                $table->string('reversal_refund_id', 191)->nullable();
                $table->string('reversal_status', 20)->nullable();
                $table->dateTime('reversal_started_at')->nullable();
                $table->dateTime('reversal_checked_at')->nullable();
            });
        }
    }
};
