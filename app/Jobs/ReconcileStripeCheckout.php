<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\StoreStripeCheckoutSession;
use App\Services\StripeRecoveryGateway;
use App\Services\StripeWebhookInbox;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileStripeCheckout implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 900;

    public int $timeout = 60;

    public function __construct(public readonly int $paymentId) {}

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(
        StripeRecoveryGateway $stripe,
        StoreStripeCheckoutSession $sessions,
        StripeWebhookInbox $inbox,
    ): void {
        $payment = Payment::with('order')->findOrFail($this->paymentId);
        if ($payment->provider !== Payment::STRIPE || in_array($payment->status, [PaymentStatus::Paid, PaymentStatus::Review], true)) {
            return;
        }

        $session = $stripe->checkout($payment);
        if ($session === null) {
            $this->recordCheck($payment, 'unresolved');

            return;
        }

        $sessions->handle($payment, $session);

        if ($session->payment_status !== 'paid') {
            $this->recordCheck($payment, $session->status === 'expired' ? 'closed' : 'matched');

            return;
        }

        // Reuse the original Stripe event so fulfillment checks the actual capture time //
        $event = $stripe->captureEvent($payment, $session);
        if ($event !== null) {
            $inbox->store($event);
        }

        // A paid session without its original capture event still requires review.
        $this->recordCheck($payment, $event !== null ? 'matched' : 'unresolved');
    }

    private function recordCheck(Payment $payment, string $status): void
    {
        // Persist the lookup outcome so the next scan can throttle retries //
        Payment::whereKey($payment->id)->toBase()->update([
            'provider_checked_at' => now(),
            'provider_recovery_status' => $status,
        ]);
    }
}
