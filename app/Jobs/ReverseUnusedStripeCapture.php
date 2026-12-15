<?php

namespace App\Jobs;

use App\Models\StripePaymentCapture;
use App\Services\StripeCheckoutGateway;
use App\Services\StripeRecoveryGateway;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Stripe\Refund;
use Stripe\Service\RefundService;

class ReverseUnusedStripeCapture implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $captureId) {}

    public function uniqueId(): string
    {
        return (string) $this->captureId;
    }

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(StripeCheckoutGateway $stripe): void
    {
        $capture = DB::transaction(function (): ?StripePaymentCapture {
            $capture = StripePaymentCapture::lockForUpdate()->findOrFail($this->captureId);
            if (! in_array($capture->reconciliation_reason, StripePaymentCapture::REVERSIBLE_REASONS, true)
                || in_array($capture->reversal_status, ['succeeded', 'failed', 'canceled'], true)) {
                return null;
            }

            if ($capture->reversal_started_at === null) {
                $capture->reversal_started_at = now();
                $capture->save();
            }

            return $capture;
        }, attempts: 3);

        if ($capture === null) {
            return;
        }

        $reference = $capture->reversal_request_key ?? $capture->stripe_intent_id;
        $refund = $this->resolveRefund($stripe->client()->refunds, $capture, $reference);
        if ($refund !== null) {
            if (! is_string($refund->id) || ! str_starts_with($refund->id, 're_')
                || $refund->payment_intent !== $capture->stripe_intent_id
                || $refund->amount !== $capture->amount_minor || $refund->currency !== strtolower($capture->currency)
                || $refund->metadata?->refund_ref !== $reference
                || ! in_array($refund->status, ['pending', 'requires_action', 'succeeded', 'failed', 'canceled'], true)) {
                throw new RuntimeException('Stripe returned a refund that does not match the unused capture.');
            }

            $capture->reversal_refund_id = $refund->id;
            $capture->reversal_status = $refund->status;
        }

        $capture->reversal_checked_at = now();
        $capture->save();
    }

    private function resolveRefund(RefundService $refunds, StripePaymentCapture $capture, string $reference): ?Refund
    {
        $intent = $capture->stripe_intent_id;
        if ($capture->reversal_refund_id !== null) {
            return $refunds->retrieve($capture->reversal_refund_id);
        }

        if ($capture->reversal_started_at->gt(now()->subHours(StripeRecoveryGateway::RETRY_HOURS))) {
            return $refunds->create([
                'payment_intent' => $intent,
                'amount' => $capture->amount_minor,
                'metadata' => ['refund_ref' => $reference],
            ], ['idempotency_key' => 'refund:'.$reference]);
        }

        // After the provider's idempotency window, only look up the original submission.
        foreach ($refunds->all(['payment_intent' => $intent, 'limit' => 100])->autoPagingIterator() as $candidate) {
            if ($candidate->metadata?->refund_ref === $reference) {
                return $candidate;
            }
        }

        return null;
    }
}
