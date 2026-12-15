<?php

namespace App\Services;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ApplyStripeRefund
{
    public function __construct(private DisputeLedger $disputes) {}

    public function handle(Refund $refund, array $snapshot, CarbonInterface $occurredAt): bool
    {
        // Lock the payment and refund before validating that the Stripe snapshot matches both //
        return DB::transaction(function () use ($refund, $snapshot, $occurredAt): bool {
            $payment = Payment::lockForUpdate()->findOrFail($refund->payment_id);
            $refund = Refund::lockForUpdate()->findOrFail($refund->id);
            $providerId = $snapshot['id'] ?? null;
            $refund->setRelation('payment', $payment);
            $currency = $refund->currency();
            $state = is_string($snapshot['status'] ?? null) ? RefundStatus::fromStripe($snapshot['status']) : null;

            if (($snapshot['object'] ?? null) !== 'refund'
                || ! is_string($providerId) || ! preg_match('/\Are_[A-Za-z0-9_]{1,188}\z/', $providerId)
                || ($refund->provider_refund_id !== null && $refund->provider_refund_id !== $providerId)
                || ($snapshot['payment_intent'] ?? null) !== $refund->stripeIntentId()
                || ($snapshot['metadata']['refund_ref'] ?? null) !== $refund->request_key
                || ($snapshot['amount'] ?? null) !== $refund->amount_minor
                || ($snapshot['currency'] ?? null) !== strtolower($currency)
                || $state === null) {
                return false;
            }

            // Allow a later provider failure to reverse a refund that already posted a debit //
            $wasSuccessful = $refund->status === RefundStatus::Succeeded;

            if ($refund->status !== RefundStatus::Pending && ! ($wasSuccessful && $state === RefundStatus::Failed)) {
                return true;
            }

            $refund->update([
                'provider_refund_id' => $providerId,
                'status' => $state,
                'refunded_at' => $state === RefundStatus::Succeeded ? $occurredAt : null,
            ]);

            // Defer ledger changes while a dispute and refund still need joint reconciliation //
            if ($payment->disputes()->where('needs_reconciliation', true)->lockForUpdate()->first(['id']) === null) {
                $this->settleLedger($refund, $currency, $occurredAt);

                if ($refund->stripe_payment_capture_id === null && $state !== RefundStatus::Pending) {
                    foreach ($payment->disputes()->orderBy('id')->lockForUpdate()->get() as $dispute) {
                        $this->disputes->settle($payment, $dispute, $occurredAt);
                    }
                }
            }

            return true;
        }, attempts: 5);
    }

    public function settleLedger(Refund $refund, string $currency, CarbonInterface $occurredAt): void
    {
        // Apply seller adjustments only to order-line refunds //
        if ($refund->stripe_payment_capture_id !== null) {
            return;
        }

        if ($refund->status === RefundStatus::Succeeded) {
            $this->postLedgerAdjustment($refund, $currency, $refund->refunded_at ?? $occurredAt, reversal: false);
        } elseif ($refund->status === RefundStatus::Failed) {
            $this->postLedgerAdjustment($refund, $currency, $occurredAt, reversal: true);
        }
    }

    private function postLedgerAdjustment(Refund $refund, string $currency, CarbonInterface $occurredAt, bool $reversal): void
    {
        $debits = $refund->items()->where('seller_debit_minor', '>', 0)->with('orderItem:id,seller_order_id')->get();

        $kind = $reversal ? 'refund_reversal' : 'refund';

        foreach ($debits as $item) {
            // Use a stable source key so replay cannot post the same adjustment twice //
            $source = $kind.':refund_item:'.$item->id;
            $ledger = DB::table('seller_ledger_entries');

            if ((clone $ledger)->where('source_key', $source)->lockForUpdate()->first(['id']) !== null
                || ($reversal && (clone $ledger)->where('source_key', 'refund:refund_item:'.$item->id)->lockForUpdate()->first(['id']) === null)) {
                continue;
            }

            $ledger->insert([
                'seller_id' => $item->seller_id,
                'seller_order_id' => $item->orderItem->seller_order_id,
                'refund_item_id' => $item->id,
                'kind' => $kind,
                'amount_minor' => $reversal ? $item->seller_debit_minor : -$item->seller_debit_minor,
                'currency' => $currency,
                'source_key' => $source,
                'available_at' => $occurredAt,
                'created_at' => now(),
            ]);
        }
    }
}
