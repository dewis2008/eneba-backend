<?php

namespace App\Services;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\Refund;
use App\Models\RefundItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DisputeLedger
{
    public function settle(Payment $payment, PaymentDispute $dispute, Carbon $occurredAt): void
    {
        // Only adjust earnings for a resolved allocation on the order's confirming payment //
        $order = $payment->order;

        if ($dispute->needs_reconciliation || $order->confirmed_payment_id !== $payment->id
            || $dispute->stripe_intent_id !== $payment->provider_payment_id || $dispute->currency !== $payment->currency) {
            return;
        }

        $groups = $order->sellerOrders()->with('items')->orderBy('id')->get();
        $refunds = Refund::where('payment_id', $payment->id)->whereNull('stripe_payment_capture_id')
            ->where('status', RefundStatus::Succeeded)->orderBy('id')->lockForUpdate()->get(['id', 'amount_minor']);
        $refundItems = RefundItem::whereIn('refund_id', $refunds->modelKeys())->lockForUpdate()->get()->groupBy('order_item_id');

        // Subtract successful refunds from each seller group's buyer amount and proceeds //
        $eligibility = $groups->mapWithKeys(function ($group) use ($refundItems): array {
            $buyer = 0;
            $seller = 0;

            foreach ($group->items as $item) {
                $returned = $refundItems->get($item->id, collect());
                $buyer += max(0, $item->quantity * $item->unit_price_minor - $item->discount_minor
                    + $item->tax_minor + $item->buyer_fee_minor
                    - $returned->sum(fn ($refund) => $refund->merchandise_minor + $refund->tax_minor + $refund->buyer_fee_minor));
                $seller += $returned->sum('seller_debit_minor');
            }

            return [$group->id => ['buyer_remaining' => $buyer, 'seller_refunded' => $seller]];
        });

        $eligibleBuyer = $eligibility->sum('buyer_remaining');
        $disputed = max(0, min($dispute->amount_minor, $eligibleBuyer, $payment->amount_minor - $refunds->sum('amount_minor')));
        $chargeback = in_array($dispute->provider_status, PaymentDispute::FORMAL_STATUSES, true)
            && in_array($dispute->status, [PaymentDispute::OPEN, PaymentDispute::LOST], true);

        foreach ($groups as $group) {
            $ledger = DB::table('seller_ledger_entries')->where('seller_order_id', $group->id)->where('currency', $payment->currency)
                ->lockForUpdate()->get(['kind', 'dispute_id', 'amount_minor']);
            $sale = $ledger->where('kind', 'sale')->sum('amount_minor');
            $entries = $ledger->whereIn('kind', ['dispute', 'dispute_reversal']);
            $mine = $entries->where('dispute_id', $dispute->id);
            $otherExposure = max(0, -$entries->where('dispute_id', '!=', $dispute->id)->sum('amount_minor'));

            // Cap this dispute's debit by the seller's remaining sale after other dispute exposure //
            $remaining = max(0, $sale - $eligibility[$group->id]['seller_refunded']);
            $target = $chargeback && $eligibleBuyer > 0 && $eligibility[$group->id]['buyer_remaining'] > 0
                ? min(intdiv($disputed * $remaining, $eligibleBuyer), max(0, $remaining - $otherExposure))
                : 0;
            $adjustment = -$target - $mine->sum('amount_minor');

            if ($adjustment !== 0) {
                DB::table('seller_ledger_entries')->insert([
                    'seller_id' => $group->seller_id,
                    'seller_order_id' => $group->id,
                    'dispute_id' => $dispute->id,
                    'kind' => $adjustment < 0 ? 'dispute' : 'dispute_reversal',
                    'source_key' => "dispute:{$dispute->id}:seller_order:{$group->id}:".$mine->count(),
                    'amount_minor' => $adjustment,
                    'currency' => $payment->currency,
                    'available_at' => $occurredAt,
                    'created_at' => now(),
                ]);
            }
        }
    }
}
