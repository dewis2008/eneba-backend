<?php

namespace App\Jobs;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\ApplyStripeRefund;
use App\Services\StripeRecoveryGateway;
use App\Services\StripeRefundGateway;
use DomainException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class SubmitStripeRefund implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $refundId) {}

    public function uniqueId(): string
    {
        return (string) $this->refundId;
    }

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(StripeRefundGateway $stripe, ApplyStripeRefund $updates): void
    {
        // Lock the payment before claiming a refund so a dispute can defer submission //
        $paymentId = Refund::findOrFail($this->refundId)->payment_id;
        $submission = DB::transaction(function () use ($paymentId): ?Refund {
            $payment = Payment::lockForUpdate()->findOrFail($paymentId);
            $refund = Refund::lockForUpdate()->findOrFail($this->refundId);

            if ($refund->status !== RefundStatus::Pending || $refund->provider_refund_id !== null) {
                return null;
            }

            if ($refund->stripe_payment_capture_id === null && $refund->submission_started_at === null
                && $payment->disputes()->where('needs_reconciliation', true)->exists()) {
                return null;
            }

            // A retry beyond Stripe's idempotency window could issue the same refund twice.
            if ($refund->submission_started_at?->lte(now()->subHours(StripeRecoveryGateway::RETRY_HOURS))) {
                throw new DomainException('The refund needs reconciliation before it can be resubmitted.');
            }

            // Record the first attempt before calling Stripe so an uncertain result can be recovered //
            if ($refund->submission_started_at === null) {
                $refund->update(['submission_started_at' => now()]);
            }

            return $refund->setRelation('payment', $payment);
        }, attempts: 5);

        if ($submission !== null && ! $updates->handle($submission, $stripe->create($submission), now())) {
            throw new DomainException('The Stripe refund response does not match the stored refund.');
        }
    }
}
