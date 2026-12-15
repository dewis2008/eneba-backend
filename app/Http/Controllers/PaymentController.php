<?php

namespace App\Http\Controllers;

use App\Http\Resources\PaymentResource;
use App\Models\Order;
use App\Services\SimulateOrderPayment;
use Illuminate\Http\JsonResponse;

class PaymentController
{
    public function store(Order $order, SimulateOrderPayment $payment): JsonResponse
    {
        return (new PaymentResource($payment->handle($order->id)))->response()->setStatusCode(200);
    }

    public function show(Order $order, string $payment): PaymentResource
    {
        return new PaymentResource($order->payments()->findOrFail($payment)->setRelation('order', $order));
    }
}
