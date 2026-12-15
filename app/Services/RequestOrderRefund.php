<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Jobs\SubmitStripeRefund;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\Refund;
use App\Models\RefundItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RequestOrderRefund
{
    public function handle(Order $order, string $key, array $items, ?string $reason): Refund
    {
        // Canonicalize line order before hashing the refund request for idempotent retries //
        $items = collect($items)->mapWithKeys(fn (array $item) => [$item['order_item_id'] => $item['amount_minor'] ?? null])->sortKeys();
        $keyHash = hash('sha256', $key);
        $requestHash = hash('sha256', json_encode([$items->all(), $reason], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($order, $items, $reason, $keyHash, $requestHash): Refund {
            $payment = Payment::where('order_id', $order->id)->lockForUpdate()->find($order->confirmed_payment_id);
            abort_unless(
                $order->status === Order::FULFILLED && $payment?->status === PaymentStatus::Paid
                    && $payment->provider === Payment::STRIPE && $payment->provider_payment_id !== null,
                409,
                'Only a fulfilled order with a captured Stripe payment can be refunded.',
            );

            $refunds = Refund::where('payment_id', $payment->id)->whereNull('stripe_payment_capture_id');
            // Check the saved request before allocating more of the captured amount //
            $previous = (clone $refunds)->where('idempotency_key_hash', $keyHash)->first();

            if ($previous !== null) {
                abort_unless($previous->request_hash === $requestHash, 409, 'This idempotency key was used for a different refund.');

                if ($previous->status === RefundStatus::Pending && $previous->provider_refund_id === null) {
                    SubmitStripeRefund::dispatch($previous->id)->afterCommit();
                }

                return $previous->load('items');
            }

            abort_if(
                $payment->disputes()->where('stripe_intent_id', $payment->provider_payment_id)
                    ->whereIn('status', [PaymentDispute::OPEN, PaymentDispute::LOST])
                    ->whereIn('provider_status', PaymentDispute::FORMAL_STATUSES)->exists(),
                409,
                'This payment is disputed.',
            );

            // This payment lock serializes all allocations before any Stripe call is made.
            $counted = $refunds->whereIn('status', [RefundStatus::Pending, RefundStatus::Succeeded]);
            $capacity = $payment->amount_minor - (clone $counted)->sum('amount_minor');
            $lines = $order->items()->whereKey($items->keys()->all())->get()->keyBy('id');
            abort_unless($lines->count() === $items->count(), 422, 'All refund lines must belong to this order.');

            $earlier = RefundItem::whereIn('refund_id', (clone $counted)->select('id'))
                ->whereIn('order_item_id', $items->keys()->all())->get()->groupBy('order_item_id');
            $allocations = [];
            $total = 0;

            foreach ($items as $lineId => $requested) {
                $line = $lines->get($lineId);
                $allocation = $this->allocate($line, $earlier->get($lineId, collect()), $requested);
                $total += $allocation['merchandise_minor'] + $allocation['tax_minor'] + $allocation['buyer_fee_minor'];
                abort_if($total > $capacity, 409, 'The refund exceeds the remaining amount paid.');

                $allocations[] = ['order_item_id' => $line->id, 'order_id' => $order->id, 'seller_id' => $line->seller_id, ...$allocation];
            }

            $refund = Refund::create([
                'order_id' => $order->id, 'payment_id' => $payment->id, 'request_key' => (string) Str::uuid(),
                'status' => RefundStatus::Pending, 'amount_minor' => $total, 'reason' => $reason,
                'idempotency_key_hash' => $keyHash, 'request_hash' => $requestHash,
            ]);

            $refund->items()->createMany($allocations);
            SubmitStripeRefund::dispatch($refund->id)->afterCommit();

            return $refund->load('items');
        }, attempts: 5);
    }

    private function allocate(OrderItem $line, Collection $earlier, ?int $requested): array
    {
        // Split the requested amount across the line components that have not already been refunded //
        $remaining = [
            'merchandise_minor' => $line->quantity * $line->unit_price_minor - $line->discount_minor,
            'tax_minor' => $line->tax_minor,
            'buyer_fee_minor' => $line->buyer_fee_minor,
            'seller_debit_minor' => $line->seller_proceeds_minor,
            'commission_reversal_minor' => $line->commission_minor,
        ];

        foreach ($remaining as $field => $amount) {
            $remaining[$field] = $amount - $earlier->sum($field);
            abort_if(! is_int($remaining[$field]) || $remaining[$field] < 0 || $remaining[$field] > 99_999_999, 409, 'This line cannot be refunded with its stored amounts.');
        }

        $remainingTotal = $remaining['merchandise_minor'] + $remaining['tax_minor'] + $remaining['buyer_fee_minor'];
        $amount = $requested ?? $remainingTotal;
        abort_if($amount < 1 || $amount > $remainingTotal, 409, 'The refund exceeds the remaining amount on an order line.');

        // Allocate against remaining components so successive partial refunds settle rounding on the final refund.
        $merchandise = intdiv($amount * $remaining['merchandise_minor'], $remainingTotal);
        $merchandiseAndTax = intdiv($amount * ($remaining['merchandise_minor'] + $remaining['tax_minor']), $remainingTotal);

        return [
            'merchandise_minor' => $merchandise,
            'tax_minor' => $merchandiseAndTax - $merchandise,
            'buyer_fee_minor' => $amount - $merchandiseAndTax,
            'seller_debit_minor' => intdiv($amount * $remaining['seller_debit_minor'], $remainingTotal),
            'commission_reversal_minor' => intdiv($amount * $remaining['commission_reversal_minor'], $remainingTotal),
        ];
    }
}
