<?php

namespace App\Jobs;

use App\Enums\FinancialRecord;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\Refund;
use App\Services\ApplyStripeRefund;
use App\Services\SettleStripeTransfer;
use App\Services\StoreStripeCheckoutSession;
use App\Services\StripeRecoveryGateway;
use App\Services\StripeWebhookInbox;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Queue\Queueable;
use LogicException;

class ReconcileStripeOperation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 900;

    public int $timeout = 60;

    public function __construct(public readonly FinancialRecord $record, public readonly int $id) {}

    public function uniqueId(): string
    {
        // Keep equal numeric IDs from different financial record types independent //
        return $this->record->value.':'.$this->id;
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(
        StripeRecoveryGateway $stripe,
        ApplyStripeRefund $refunds,
        SettleStripeTransfer $transfers,
        StoreStripeCheckoutSession $sessions,
        StripeWebhookInbox $inbox,
    ): void {
        // Recover each operation through its provider-specific settlement path //
        match ($this->record) {
            FinancialRecord::Refunds => $this->refund($stripe, $refunds),
            FinancialRecord::Transfers => $this->transfer($stripe, $transfers),
            FinancialRecord::Payments => $this->checkout($stripe, $sessions, $inbox),
            default => throw new LogicException('Unsupported Stripe recovery operation.'),
        };
    }

    private function refund(StripeRecoveryGateway $stripe, ApplyStripeRefund $refunds): void
    {
        $refund = Refund::with(['payment', 'stripeCapture'])->findOrFail($this->id);
        if ($refund->status !== RefundStatus::Pending || $refund->payment->provider !== Payment::STRIPE) {
            return;
        }

        $snapshot = $stripe->refund($refund);
        // Apply the provider refund through the same settlement path as a webhook //
        $matched = $snapshot !== null && $refunds->handle($refund, $snapshot, now());
        $this->recordCheck($refund, $matched ? 'matched' : 'unresolved');
    }

    private function transfer(StripeRecoveryGateway $stripe, SettleStripeTransfer $transfers): void
    {
        $payout = Payout::findOrFail($this->id);
        if ($payout->provider !== Payout::PROVIDER || $payout->status !== Payout::PENDING || $payout->submission_started_at === null) {
            return;
        }

        $snapshot = $stripe->transfer($payout);
        // Let the transfer settlement verify that the receipt belongs to this debit //
        $matched = $snapshot !== null && $transfers->record($payout, $snapshot);
        $this->recordCheck($payout, $matched ? 'matched' : 'unresolved');
    }

    private function checkout(StripeRecoveryGateway $stripe, StoreStripeCheckoutSession $sessions, StripeWebhookInbox $inbox): void
    {
        $payment = Payment::with('order')->findOrFail($this->id);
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
            $inbox->storePlatformEvent($event, $stripe->liveMode());
        }

        // A paid session without its original capture event still requires review.
        $this->recordCheck($payment, $event !== null ? 'matched' : 'unresolved');
    }

    private function recordCheck(Model $operation, string $status): void
    {
        // Persist the lookup outcome so the next scan can throttle retries //
        $operation->newQuery()->whereKey($operation->getKey())->toBase()->update([
            'provider_checked_at' => now(),
            'provider_recovery_status' => $status,
        ]);
    }
}
