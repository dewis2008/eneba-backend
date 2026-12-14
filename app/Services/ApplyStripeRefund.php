<?php

namespace App\Services;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ApplyStripeRefund
{
    public function handle(Refund $refund, array $snapshot, Carbon $occurredAt): bool
    {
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

            $wasSuccessful = $refund->status === RefundStatus::Succeeded;

            if ($refund->status !== RefundStatus::Pending && ! ($wasSuccessful && $state === RefundStatus::Failed)) {
                return true;
            }

            $refund->update([
                'provider_refund_id' => $providerId,
                'status' => $state,
                'refunded_at' => $state === RefundStatus::Succeeded ? $occurredAt : null,
            ]);

            if ($refund->stripe_payment_capture_id !== null) {
                return true;
            }

            if ($state === RefundStatus::Succeeded) {
                $this->postLedgerAdjustment($refund, $currency, $occurredAt, reversal: false);
            } elseif ($wasSuccessful) {
                $this->postLedgerAdjustment($refund, $currency, $occurredAt, reversal: true);
            }

            return true;
        }, attempts: 5);
    }

    private function postLedgerAdjustment(Refund $refund, string $currency, Carbon $occurredAt, bool $reversal): void
    {
        $debits = $refund->items()->where('seller_debit_minor', '>', 0)->with('orderItem:id,seller_order_id')->get();

        $kind = $reversal ? 'refund_reversal' : 'refund';

        foreach ($debits as $item) {
            DB::table('seller_ledger_entries')->insert([
                'seller_id' => $item->seller_id,
                'seller_order_id' => $item->orderItem->seller_order_id,
                'refund_item_id' => $item->id,
                'kind' => $kind,
                'amount_minor' => $reversal ? $item->seller_debit_minor : -$item->seller_debit_minor,
                'currency' => $currency,
                'source_key' => $kind.':refund_item:'.$item->id,
                'available_at' => $occurredAt,
                'created_at' => now(),
            ]);
        }
    }
}
