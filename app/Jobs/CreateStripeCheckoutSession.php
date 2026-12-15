<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\StoreStripeCheckoutSession;
use App\Services\StripeCheckoutGateway;
use App\Services\StripeRecoveryGateway;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class CreateStripeCheckoutSession implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $paymentId) {}

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(StripeCheckoutGateway $stripe, StoreStripeCheckoutSession $sessions): void
    {
        // Claim the pending attempt under the same order lock used for capture and expiry //
        $candidate = Payment::findOrFail($this->paymentId);
        $payment = DB::transaction(function () use ($candidate): ?Payment {
            $order = Order::lockForUpdate()->findOrFail($candidate->order_id);
            $payment = Payment::lockForUpdate()->findOrFail($candidate->id);

            if ($payment->status !== PaymentStatus::Pending || $payment->checkout_session_id !== null) {
                return null;
            }

            if (! $order->canAcceptPayment()) {
                $payment->update(['status' => PaymentStatus::Expired]);

                return null;
            }

            // Use the first submission time to decide whether Stripe can safely deduplicate a retry //
            $started = $payment->checkout_submission_started_at ?? $payment->created_at;
            if ($started->lte(now()->subHours(StripeRecoveryGateway::RETRY_HOURS))) {
                return null;
            }

            if ($payment->checkout_submission_started_at === null) {
                $payment->forceFill(['checkout_submission_started_at' => now()])->save();
            }

            return $payment->setRelation('order', $order);
        }, attempts: 3);

        if ($payment === null) {
            return;
        }

        // Call Stripe after releasing the database locks //
        $session = $stripe->create($payment->order, $payment);

        if (! is_string($session->id) || ! is_string($session->url) || $session->url === '') {
            throw new UnexpectedValueException('Stripe did not return a usable Checkout Session.');
        }

        $sessions->handle($payment, $session);
    }
}
