<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Jobs\CreateStripeCheckoutSession;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StartStripeCheckout
{
    public function handle(Order $order): Payment
    {
        // Reuse the order's recent Stripe attempt while its reservation remains valid //
        return DB::transaction(function () use ($order): Payment {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            abort_unless($order->canAcceptPayment(), 409, 'This order no longer accepts payment.');
            abort_unless($order->total_minor > 0 && $order->total_minor <= 99_999_999, 409, 'This order total is outside the Stripe payment range.');

            $payment = $order->payments()->where('provider', Payment::STRIPE)
                ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Ready, PaymentStatus::Failed])->latest('id')->first()
                ?? $order->payments()->create([
                    'provider' => Payment::STRIPE,
                    'request_key' => (string) Str::uuid(),
                    'status' => PaymentStatus::Pending,
                    'amount_minor' => $order->total_minor,
                    'currency' => $order->currency,
                ]);

            if ($payment->status === PaymentStatus::Pending && $payment->checkout_session_id === null) {
                CreateStripeCheckoutSession::dispatch($payment->id)->afterCommit();
            }

            return $payment->setRelation('order', $order);
        }, attempts: 3);
    }
}
