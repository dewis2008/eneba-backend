<?php

namespace App\Http\Controllers;

use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Services\StartStripeCheckout;
use Illuminate\Http\JsonResponse;

class PaymentController
{
    public function store(Order $order, StartStripeCheckout $checkout): JsonResponse
    {
        abort_unless(is_string(config('services.stripe.secret')) && config('services.stripe.secret') !== '', 503, 'Stripe Checkout is unavailable.');

        // Return the accepted attempt so the buyer can poll for a Checkout URL //
        return (new PaymentResource($checkout->handle($order)))->response()->setStatusCode(202);
    }

    public function show(Order $order, string $payment): PaymentResource
    {
        // Locate the Stripe attempt inside the buyer's authorized order //
        $record = $order->payments()->where('provider', Payment::STRIPE)->findOrFail($payment);

        return new PaymentResource($record->setRelation('order', $order));
    }
}
