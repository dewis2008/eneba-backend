<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SimulateOrderPayment
{
    public function __construct(private FulfillOrder $fulfillment) {}

    public function handle(int $orderId): Payment
    {
        try {
            return DB::transaction(function () use ($orderId): Payment {
                // Serialize payment attempts with each other and with reservation expiry.
                $order = Order::lockForUpdate()->findOrFail($orderId);

                if (in_array($order->status, [OrderStatus::Confirmed, OrderStatus::Fulfilled], true)) {
                    $payment = $order->payments()->whereKey($order->confirmed_payment_id)->first();
                    abort_unless($payment?->status === PaymentStatus::Paid, 409, 'This order has no confirmed payment.');

                    if ($order->status === OrderStatus::Confirmed) {
                        $this->fulfillment->handle($order->id);
                    }

                    return $payment;
                }

                abort_unless($order->canAcceptPayment(), 409, 'This order no longer accepts payment.');

                $payment = $order->payments()->create([
                    'provider' => Payment::SIMULATED,
                    'request_key' => (string) Str::uuid(),
                    'status' => PaymentStatus::Paid,
                    'amount_minor' => $order->total_minor,
                    'currency' => $order->currency,
                    'paid_at' => now(),
                ]);

                $order->update(['status' => OrderStatus::Confirmed, 'confirmed_payment_id' => $payment->id]);
                $this->fulfillment->handle($order->id);

                return $payment;
            }, attempts: 5);
        } catch (DomainException) {
            abort(409, 'This order cannot be fulfilled with its reserved keys.');
        }
    }
}
