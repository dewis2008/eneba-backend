<?php

namespace App\Jobs;

use App\Enums\FinancialRecord;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\Refund;
use App\Services\StripeRecoveryGateway;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileStalledProviderOperations implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public function handle(): void
    {
        // Give normal workers time to run and limit how often unresolved operations look up Stripe //
        $stalled = now()->subMinutes(5);
        $lookupDue = now()->subHour();
        $retryCutoff = now()->subHours(StripeRecoveryGateway::RETRY_HOURS);

        // Recover accepted events whose original queue job never completed //
        PaymentEvent::where('provider', Payment::STRIPE)->where('status', PaymentEvent::RECEIVED)
            ->where('created_at', '<=', $stalled)->whereNotNull('payload')->select('id')
            ->eachById(fn (PaymentEvent $event) => ProcessStripeWebhook::dispatch($event->id));

        // Submit refunds within the retry window and look up older or already recorded submissions //
        Refund::where('status', RefundStatus::Pending)->where('updated_at', '<=', $stalled)
            ->whereHas('payment', fn (Builder $payment) => $payment->where('provider', Payment::STRIPE))
            ->where(fn (Builder $refund) => $refund->whereNull('provider_checked_at')->orWhere('provider_checked_at', '<=', $lookupDue))
            ->select(['id', 'provider_refund_id', 'submission_started_at'])
            ->eachById(function (Refund $refund) use ($retryCutoff): void {
                if ($refund->provider_refund_id !== null || $refund->submission_started_at?->lte($retryCutoff)) {
                    ReconcileStripeOperation::dispatch(FinancialRecord::Refunds, $refund->id);
                } else {
                    SubmitStripeRefund::dispatch($refund->id);
                }
            });

        // Look up old pending transfers without sending a fresh transfer request //
        Payout::where('provider', Payout::PROVIDER)->where('status', Payout::PENDING)
            ->where('submission_started_at', '<=', now()->subHours(Payout::RETRY_HOURS))
            ->where(fn (Builder $payout) => $payout->whereNull('provider_checked_at')->orWhere('provider_checked_at', '<=', $lookupDue))
            ->select('id')->eachById(fn (Payout $payout) => ReconcileStripeOperation::dispatch(FinancialRecord::Transfers, $payout->id));

        // Retry missing sessions only while both the order and the retry window are open //
        Payment::where('provider', Payment::STRIPE)->where('updated_at', '<=', $stalled)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Ready, PaymentStatus::Failed, PaymentStatus::Expired])
            ->where(fn (Builder $payment) => $payment->whereNull('provider_recovery_status')->orWhere('provider_recovery_status', '!=', 'closed'))
            ->where(fn (Builder $payment) => $payment->whereNull('provider_checked_at')->orWhere('provider_checked_at', '<=', $lookupDue))
            ->where(fn (Builder $payment) => $payment->whereNull('checkout_session_id')
                ->orWhereHas('order', fn (Builder $order) => $order->where('expires_at', '<=', now())))
            ->with('order')->eachById(function (Payment $payment) use ($retryCutoff): void {
                $started = $payment->checkout_submission_started_at ?? $payment->created_at;
                if ($payment->status === PaymentStatus::Pending && $payment->checkout_session_id === null
                    && $payment->order->canAcceptPayment() && $started->gt($retryCutoff)) {
                    CreateStripeCheckoutSession::dispatch($payment->id);
                } else {
                    ReconcileStripeOperation::dispatch(FinancialRecord::Payments, $payment->id);
                }
            });
    }
}
