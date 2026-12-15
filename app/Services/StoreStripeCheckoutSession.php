<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session;

class StoreStripeCheckoutSession
{
    public function handle(Payment $payment, Session $session): void
    {
        // Lock the order and attempt before storing the provider session returned to the buyer //
        DB::transaction(function () use ($payment, $session): void {
            $order = Order::lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);

            if ($payment->checkout_session_id !== null && $payment->checkout_session_id !== $session->id) {
                return;
            }

            $payment->checkout_session_id = $session->id;
            $payment->checkout_url = $session->url;
            if (in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed, PaymentStatus::Ready], true)) {
                if ($session->status === 'complete' && $session->payment_status === 'paid') {
                    // The capture processor confirms payment using the original success event.
                    $payment->status = PaymentStatus::Pending;
                } elseif (! $order->canAcceptPayment() || $session->status === 'expired') {
                    $payment->status = PaymentStatus::Expired;
                } elseif ($payment->status !== PaymentStatus::Failed) {
                    $payment->status = PaymentStatus::Ready;
                }
            }

            $payment->save();
        }, attempts: 3);
    }
}
