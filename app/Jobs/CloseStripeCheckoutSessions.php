<?php

namespace App\Jobs;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Services\StripeCheckoutGateway;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Stripe\Exception\ApiErrorException;

class CloseStripeCheckoutSessions implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public function handle(StripeCheckoutGateway $stripe): void
    {
        // Find Stripe sessions whose orders can no longer accept payment //
        Payment::where('provider', Payment::STRIPE)->whereNotNull('checkout_session_id')->whereNull('checkout_closed_at')
            ->whereHas('order', fn ($order) => $order->where(fn ($closed) => $closed
                ->where('status', '!=', Order::PENDING)->orWhere('expires_at', '<=', now())))
            ->orderBy('id')->limit(100)->get()->each(function (Payment $payment) use ($stripe): void {
                try {
                    $stripe->close($payment->checkout_session_id);
                } catch (ApiErrorException $exception) {
                    report($exception);

                    return;
                }

                // Record the closure without replacing a status set by a concurrent capture //
                Payment::whereKey($payment->id)->update(['checkout_closed_at' => now()]);
                Payment::whereKey($payment->id)->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Ready, PaymentStatus::Failed])
                    ->update(['status' => PaymentStatus::Expired]);
            });
    }
}
