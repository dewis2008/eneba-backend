<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\StripeCheckoutGateway;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class CreateStripeCheckoutSession implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $paymentId) {}

    public function uniqueId(): string
    {
        return (string) $this->paymentId;
    }

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(StripeCheckoutGateway $stripe): void
    {
        $payment = Payment::with('order')->findOrFail($this->paymentId);

        if ($payment->status !== PaymentStatus::Pending) {
            return;
        }

        if (! $payment->order->canAcceptPayment()) {
            Payment::whereKey($payment->id)->where('status', PaymentStatus::Pending)->update(['status' => PaymentStatus::Expired]);

            return;
        }

        $session = $stripe->create($payment->order, $payment);

        if (! is_string($session->id) || ! is_string($session->url) || $session->url === '') {
            throw new UnexpectedValueException('Stripe did not return a usable Checkout Session.');
        }

        DB::transaction(function () use ($payment, $session): void {
            $order = Order::lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);

            $payment->checkout_session_id = $session->id;
            $payment->checkout_url = $session->url;

            if ($payment->status === PaymentStatus::Pending) {
                $payment->status = $order->canAcceptPayment() ? PaymentStatus::Ready : PaymentStatus::Expired;
            }

            $payment->save();
        }, attempts: 3);
    }

    public function failed(): void
    {
        Payment::whereKey($this->paymentId)->where('status', PaymentStatus::Pending)->update(['status' => PaymentStatus::Failed]);
    }
}
