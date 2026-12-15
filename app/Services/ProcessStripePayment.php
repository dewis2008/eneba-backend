<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\ProductKeyStatus;
use App\Jobs\ReverseUnusedStripeCapture;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\ProductKey;
use App\Models\StripePaymentCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProcessStripePayment
{
    public function __construct(private FulfillOrder $fulfillment) {}

    public function handle(int $eventId): void
    {
        // Lock the inbox row so concurrent deliveries cannot process it twice //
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
        if ($event->provider !== Payment::STRIPE || ! in_array($event->event_type, ['payment_intent.succeeded', 'payment_intent.payment_failed'], true)) {
            return null;
        }

        $intent = $event->payload['data']['object'] ?? [];
        $ref = $intent['metadata']['payment_ref'] ?? null;
        $intentId = $intent['id'] ?? null;
        $succeeded = $event->event_type === 'payment_intent.succeeded';
        $amount = $intent[$succeeded ? 'amount_received' : 'amount'] ?? null;
        $currency = $intent['currency'] ?? null;
        $timestamp = $event->payload['created'] ?? null;

        if (($intent['object'] ?? null) !== 'payment_intent' || ($succeeded && ($intent['status'] ?? null) !== 'succeeded')
            || ! is_string($ref) || ! Str::isUuid($ref)
            || ! is_string($intentId) || ! preg_match('/\Api_[A-Za-z0-9_]{1,188}\z/', $intentId)
            || ! is_int($amount) || $amount < 1
            || ! is_string($currency) || ! preg_match('/\A[a-z]{3}\z/', $currency)
            || ! is_int($timestamp) || $timestamp < 1 || $timestamp > 253402300799) {
            return null;
        }

        // Resolve the local attempt from the metadata written during Checkout creation //
        $attempt = Payment::where('provider', Payment::STRIPE)->where('request_key', $ref)->first();

        if ($attempt === null || ($intent['metadata']['order_id'] ?? null) !== (string) $attempt->order_id) {
            return null;
        }

        // Expiry and competing captures also take this order lock.
        $order = Order::lockForUpdate()->findOrFail($attempt->order_id);
        $payment = Payment::lockForUpdate()->findOrFail($attempt->id);
        $currency = strtoupper($currency);
        if (! $succeeded) {
            if ($amount !== $payment->amount_minor || $currency !== $payment->currency) {
                return null;
            }

            // Checkout can retry a declined card on the same session.
            if ($order->canAcceptPayment() && in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Ready], true)) {
                $payment->update(['status' => PaymentStatus::Failed]);
            }

            return $payment->id;
        }

        $known = StripePaymentCapture::where('stripe_intent_id', $intentId)->lockForUpdate()->first();

        if ($known !== null) {
            return $known->payment_id === $payment->id ? $payment->id : null;
        }

        // For automatic card captures this is when Stripe recorded success, not when delivery arrived.
        $capturedAt = Carbon::createFromTimestampUTC($timestamp);
        $reason = $this->reconciliationReason($order, $payment, $amount, $currency, $capturedAt, $intent['capture_method'] ?? null);
        if ($reason === null && ! $this->hasReservation($order, $capturedAt)) {
            $reason = 'reservation_unavailable';
        }

        // Keep a record of the capture even when it cannot fulfill this order //
        $capture = StripePaymentCapture::create([
            'payment_id' => $payment->id,
            'order_id' => $order->id,
            'payment_event_id' => $event->id,
            'stripe_intent_id' => $intentId,
            'amount_minor' => $amount,
            'currency' => $currency,
            'captured_at' => $capturedAt,
            'reconciliation_reason' => $reason,
        ]);

        // Confirm the eligible capture or hand the unused capture to reconciliation //
        if ($reason === null) {
            $payment->update(['status' => PaymentStatus::Paid, 'provider_payment_id' => $intentId, 'paid_at' => $capturedAt]);
            $order->update(['status' => Order::CONFIRMED, 'confirmed_payment_id' => $payment->id]);
            $this->fulfillment->handle($order->id);
        } elseif ($payment->provider_payment_id === null) {
            $payment->update(['status' => PaymentStatus::Review, 'provider_payment_id' => $intentId, 'paid_at' => $capturedAt]);
        }

        if (in_array($reason, StripePaymentCapture::REVERSIBLE_REASONS, true)) {
            ReverseUnusedStripeCapture::dispatch($capture->id)->afterCommit();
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
            $capturedAt->lt($payment->created_at) || $capturedAt->gt(now()->addMinutes(5)) => 'invalid_capture_time',
            (string) $order->total_minor !== (string) $amount || (string) $payment->amount_minor !== (string) $amount => 'amount_mismatch',
            $order->currency !== $currency || $payment->currency !== $currency => 'currency_mismatch',
            $captureMethod !== 'automatic' => 'unsupported_capture',
            $order->confirmed_payment_id !== null || $payment->provider_payment_id !== null => 'additional_capture',
            $capturedAt->gte($order->expires_at) => 'late_capture',
            $order->status !== Order::PENDING => 'reservation_unavailable',
            default => null,
        };
    }

    private function hasReservation(Order $order, Carbon $capturedAt): bool
    {
        // Confirm every order line still has its expected reserved keys at the capture time //
        $items = $order->items()->get(['id', 'quantity']);
        $keys = ProductKey::whereIn('order_item_id', $items->modelKeys())->orderBy('id')->lockForUpdate()
            ->get(['id', 'order_item_id', 'status', 'reserved_until']);
        $counts = $keys->countBy('order_item_id');

        return $items->isNotEmpty()
            && ! $items->contains(fn ($item) => $counts->get($item->id) !== $item->quantity)
            && ! $keys->contains(fn (ProductKey $key) => $key->status !== ProductKeyStatus::Reserved
                || $key->reserved_until === null || $key->reserved_until->lte($capturedAt));
    }
}
