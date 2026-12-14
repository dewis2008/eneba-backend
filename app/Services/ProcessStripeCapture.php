<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\ProductKeyStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\ProductKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProcessStripeCapture
{
    public function handle(int $eventId): void
    {
        DB::transaction(function () use ($eventId): void {
            $event = PaymentEvent::lockForUpdate()->findOrFail($eventId);

            if ($event->status !== PaymentEvent::RECEIVED) {
                return;
            }

            $paymentId = $this->process($event);
            $event->update([
                'payment_id' => $paymentId,
                'status' => $paymentId === null ? PaymentEvent::IGNORED : PaymentEvent::PROCESSED,
                'processed_at' => now(),
            ]);
        }, attempts: 5);
    }

    private function process(PaymentEvent $event): ?int
    {
        if ($event->provider !== Payment::STRIPE || $event->event_type !== 'payment_intent.succeeded') {
            return null;
        }

        $intent = $event->payload['data']['object'] ?? [];
        $ref = $intent['metadata']['payment_ref'] ?? null;
        $intentId = $intent['id'] ?? null;
        $amount = $intent['amount_received'] ?? null;
        $currency = $intent['currency'] ?? null;
        $timestamp = $event->payload['created'] ?? null;

        if (($intent['object'] ?? null) !== 'payment_intent' || ($intent['status'] ?? null) !== 'succeeded'
            || ! is_string($ref) || ! Str::isUuid($ref)
            || ! is_string($intentId) || ! preg_match('/\Api_[A-Za-z0-9_]{1,188}\z/', $intentId)
            || ! is_int($amount) || $amount < 1
            || ! is_string($currency) || ! preg_match('/\A[a-z]{3}\z/', $currency)
            || ! is_int($timestamp) || $timestamp < 1 || $timestamp > 253402300799) {
            return null;
        }

        $attempt = Payment::where('provider', Payment::STRIPE)->where('request_key', $ref)->first();

        if ($attempt === null || ($intent['metadata']['order_id'] ?? null) !== (string) $attempt->order_id) {
            return null;
        }

        // Expiry and competing captures also take this order lock.
        $order = Order::lockForUpdate()->findOrFail($attempt->order_id);
        $payment = Payment::lockForUpdate()->findOrFail($attempt->id);
        $known = DB::table('stripe_payment_captures')->where('stripe_intent_id', $intentId)->lockForUpdate()->first();

        if ($known !== null) {
            return $known->payment_id === $payment->id ? $payment->id : null;
        }

        $currency = strtoupper($currency);
        // For automatic card captures this is when Stripe recorded success, not when delivery arrived.
        $capturedAt = Carbon::createFromTimestampUTC($timestamp);
        $reason = $this->reconciliationReason($order, $payment, $amount, $currency, $capturedAt, $intent['capture_method'] ?? null);
        $keys = $reason === null ? $this->reservedKeys($order, $capturedAt) : null;

        if ($reason === null && $keys === null) {
            $reason = 'reservation_unavailable';
        }

        DB::table('stripe_payment_captures')->insert([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'payment_event_id' => $event->id,
            'stripe_intent_id' => $intentId,
            'amount_minor' => $amount,
            'currency' => $currency,
            'captured_at' => $capturedAt,
            'reconciliation_reason' => $reason,
            'created_at' => now(),
        ]);

        if ($reason === null) {
            $payment->update(['status' => PaymentStatus::Paid, 'provider_payment_id' => $intentId, 'paid_at' => $capturedAt]);
            ProductKey::whereKey($keys->modelKeys())->update([
                'status' => ProductKeyStatus::Sold,
                'sold_at' => $capturedAt,
                'reserved_until' => null,
            ]);
            $order->update(['status' => Order::CONFIRMED, 'confirmed_payment_id' => $payment->id]);
        } elseif ($payment->provider_payment_id === null) {
            $payment->update(['status' => PaymentStatus::Review, 'provider_payment_id' => $intentId, 'paid_at' => $capturedAt]);
        }

        return $payment->id;
    }

    private function reconciliationReason(
        Order $order,
        Payment $payment,
        int $amount,
        string $currency,
        Carbon $capturedAt,
        mixed $captureMethod,
    ): ?string {
        return match (true) {
            $order->confirmed_payment_id !== null || $payment->provider_payment_id !== null => 'additional_capture',
            (string) $order->total_minor !== (string) $amount || (string) $payment->amount_minor !== (string) $amount => 'amount_mismatch',
            $order->currency !== $currency || $payment->currency !== $currency => 'currency_mismatch',
            $captureMethod !== 'automatic' => 'unsupported_capture',
            $capturedAt->lt($payment->created_at) || $capturedAt->gt(now()->addMinutes(5)) => 'invalid_capture_time',
            $capturedAt->gte($order->expires_at) => 'late_capture',
            $order->status !== Order::PENDING => 'reservation_unavailable',
            default => null,
        };
    }

    private function reservedKeys(Order $order, Carbon $capturedAt): ?Collection
    {
        $items = $order->items()->get(['id', 'quantity']);
        $keys = ProductKey::whereIn('order_item_id', $items->modelKeys())->orderBy('id')->lockForUpdate()
            ->get(['id', 'order_item_id', 'status', 'reserved_until']);
        $counts = $keys->countBy('order_item_id');

        if ($items->isEmpty() || $items->contains(fn ($item) => $counts->get($item->id) !== $item->quantity)
            || $keys->contains(fn (ProductKey $key) => $key->status !== ProductKeyStatus::Reserved
                || $key->reserved_until === null || $key->reserved_until->lte($capturedAt))) {
            return null;
        }

        return $keys;
    }
}
