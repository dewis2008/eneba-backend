<?php

namespace App\Services;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\SellerTransferHold;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class ReconcileDisputeRefunds
{
    public function __construct(
        private StripeDisputeGateway $stripe,
        private StoreStripeDispute $disputes,
        private ApplyStripeRefund $refunds,
        private DisputeLedger $ledger,
    ) {}

    public function handle(int $id): void
    {
        // Skip disputes that no longer have an unresolved refund overlap //
        $dispute = PaymentDispute::findOrFail($id);

        // ||Keep a newer observation that arrived while the Stripe lookup was running //
        if (! $dispute->needs_reconciliation) {
            return;
        }

        // Fetch current Stripe objects outside the payment transaction //
        $observedAt = now()->startOfSecond();
        $snapshot = $this->stripe->dispute($dispute->provider_dispute_id);
        $refundSnapshots = $this->stripe->refunds($dispute);

        if (($snapshot['id'] ?? null) !== $dispute->provider_dispute_id
            || StoreStripeDispute::intentId($snapshot) !== $dispute->stripe_intent_id) {
            throw new UnexpectedValueException('Unexpected Stripe dispute during reconciliation.');
        }

        DB::transaction(function () use ($dispute, $snapshot, $refundSnapshots, $observedAt): void {
            $payment = Payment::lockForUpdate()->findOrFail($dispute->payment_id);
            $dispute = PaymentDispute::lockForUpdate()->findOrFail($dispute->id);

            if (! $dispute->needs_reconciliation || $dispute->provider_observed_at?->gt($observedAt)) {
                return;
            }

            $dispute = $this->disputes->apply($payment, $snapshot, $observedAt, authoritative: true);

            if ($dispute === null) {
                throw new UnexpectedValueException('Invalid Stripe dispute during reconciliation.');
            }

            // Check all recorded overlapping refunds before posting the financial adjustments //
            $overlap = $payment->refunds()->whereKey($dispute->overlap_refund_ids)->orderBy('id')->lockForUpdate()->get();
            $resolved = true;

            foreach ($overlap as $refund) {
                $providerRefund = $refundSnapshots[$refund->request_key] ?? null;

                if ($providerRefund === null) {
                    // A job that has never been submitted cannot race this cancellation under the payment lock.
                    if ($refund->submission_started_at === null && $refund->provider_refund_id === null
                        && $refund->status === RefundStatus::Pending) {
                        $refund->update(['status' => RefundStatus::Canceled]);

                        continue;
                    }

                    if ($refund->status === RefundStatus::Canceled && $refund->submission_started_at === null
                        && $refund->provider_refund_id === null) {
                        continue;
                    }

                    $resolved = false;

                    continue;
                }

                $status = RefundStatus::fromStripe($providerRefund['status'] ?? '');
                if (! $this->refunds->handle($refund, $providerRefund, $observedAt)
                    || $status === null || $status === RefundStatus::Pending
                    || $refund->refresh()->status !== $status) {
                    $resolved = false;
                }
            }

            // Keep the transfer holds until every overlapping refund has a settled outcome //
            if (! $resolved) {
                return;
            }

            $dispute->update(['needs_reconciliation' => false]);

            if ($payment->disputes()->where('needs_reconciliation', true)->lockForUpdate()->first(['id']) !== null) {
                return;
            }

            foreach ($payment->refunds()->whereNull('stripe_payment_capture_id')->get() as $refund) {
                $this->refunds->settleLedger($refund, $payment->currency, $observedAt);
            }

            $this->ledger->settle($payment, $dispute, $observedAt);

            foreach ($payment->disputes()->whereKeyNot($dispute->id)->orderBy('id')->get() as $other) {
                $this->ledger->settle($payment, $other, $observedAt);
            }

            // Release transfer holds after the related refund and dispute ledgers agree //
            SellerTransferHold::whereIn('payment_dispute_id', $payment->disputes()->select('id'))
                ->whereNull('released_at')->update(['released_at' => $observedAt]);
        }, attempts: 5);
    }
}
