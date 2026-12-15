<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\StripePaymentCapture;
use App\Services\StripeCheckoutGateway;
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

        if (StripeCheckoutGateway::testKey() === null) {
            return;
        }

        StripePaymentCapture::whereIn('reconciliation_reason', StripePaymentCapture::REVERSIBLE_REASONS)
            ->where(fn (Builder $capture) => $capture->whereNull('reversal_status')
                ->orWhereIn('reversal_status', ['pending', 'requires_action']))
            ->where('created_at', '<=', $stalled)
            ->where(fn (Builder $capture) => $capture->whereNull('reversal_checked_at')->orWhere('reversal_checked_at', '<=', $lookupDue))
            ->select('id')->eachById(fn (StripePaymentCapture $capture) => ReverseUnusedStripeCapture::dispatch($capture->id));

        // Retry missing sessions only while both the order and the retry window are open //
        Payment::where('provider', Payment::STRIPE)->where('updated_at', '<=', $stalled)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Ready, PaymentStatus::Failed, PaymentStatus::Expired])
            ->where(fn (Builder $payment) => $payment->whereNull('provider_recovery_status')->orWhere('provider_recovery_status', '!=', 'closed'))
            ->where(fn (Builder $payment) => $payment->whereNull('provider_checked_at')->orWhere('provider_checked_at', '<=', $lookupDue))
            ->where(fn (Builder $payment) => $payment->whereNotNull('checkout_submission_started_at')
                ->orWhere(fn (Builder $pending) => $pending->where('status', PaymentStatus::Pending)
                    ->whereHas('order', fn (Builder $order) => $order->where('expires_at', '>', now()))))
            ->with('order')->eachById(function (Payment $payment) use ($retryCutoff): void {
                $started = $payment->checkout_submission_started_at ?? $payment->created_at;
                if ($payment->status === PaymentStatus::Pending && $payment->checkout_session_id === null
                    && $payment->order->canAcceptPayment() && $started->gt($retryCutoff)) {
                    CreateStripeCheckoutSession::dispatch($payment->id);
                } else {
                    ReconcileStripeCheckout::dispatch($payment->id);
                }
            });
    }
}
