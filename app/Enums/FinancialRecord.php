<?php

namespace App\Enums;

use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\StripePaymentCapture;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

enum FinancialRecord: string
{
    case Payments = 'payments';
    case Events = 'events';
    case Captures = 'captures';
    case Refunds = 'refunds';
    case Disputes = 'disputes';
    case Transfers = 'transfers';
    case Audits = 'audits';

    public function query(): Builder|QueryBuilder
    {
        // Select the administrative response fields without exposing provider payloads or Checkout URLs //
        return match ($this) {
            self::Payments => Payment::query()->select([
                'id', 'order_id', 'status', 'provider', 'provider_payment_id', 'amount_minor', 'currency',
                'checkout_session_id', 'checkout_closed_at', 'paid_at', 'created_at', 'updated_at',
                'checkout_submission_started_at', 'provider_checked_at', 'provider_recovery_status',
            ]),
            self::Events => PaymentEvent::query()->select([
                'id', 'payment_id', 'payout_id', 'provider', 'provider_event_id', 'event_type', 'status', 'processed_at', 'created_at',
            ]),
            self::Captures => StripePaymentCapture::query()->select([
                'id', 'payment_id', 'order_id', 'payment_event_id', 'stripe_intent_id', 'amount_minor',
                'currency', 'captured_at', 'reconciliation_reason', 'created_at',
            ]),
            self::Refunds => Refund::query()->select([
                'id', 'payment_id', 'order_id', 'stripe_payment_capture_id', 'provider_refund_id', 'status',
                'amount_minor', 'refunded_at', 'created_at', 'updated_at', 'provider_checked_at', 'provider_recovery_status',
            ]),
            self::Disputes => PaymentDispute::query()->select([
                'id', 'payment_id', 'provider_dispute_id', 'stripe_intent_id', 'status', 'provider_status',
                'amount_minor', 'currency', 'fee_minor', 'fee_currency', 'opened_at', 'resolved_at',
                'needs_reconciliation', 'overlap_refund_ids', 'created_at', 'updated_at',
            ]),
            self::Transfers => Payout::query()->select([
                'id', 'seller_id', 'provider', 'provider_account_id', 'provider_payout_id', 'status', 'amount_minor',
                'currency', 'submission_started_at', 'paid_at', 'created_at', 'updated_at', 'provider_checked_at', 'provider_recovery_status',
            ]),
            self::Audits => DB::table('financial_audits'),
        };
    }

    public function supportsPaymentFilter(): bool
    {
        return in_array($this, [self::Events, self::Captures, self::Refunds, self::Disputes], true);
    }
}
