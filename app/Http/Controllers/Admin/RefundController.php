<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\StoreRefundRequest;
use App\Http\Resources\RefundResource;
use App\Models\Order;
use App\Models\Refund;
use App\Services\RequestOrderRefund;
use Illuminate\Http\JsonResponse;

class RefundController
{
    public function store(StoreRefundRequest $request, Order $order, RequestOrderRefund $refunds): JsonResponse
    {
        $secret = config('services.stripe.secret');
        abort_unless(is_string($secret) && $secret !== '', 503, 'Stripe refunds are unavailable.');

        // Reserve the validated amount before returning the queued refund //
        $refund = $refunds->handle($order, $request->validated('idempotency_key'), $request->validated('items'), $request->validated('reason'));

        return (new RefundResource($refund))->response()->setStatusCode(202);
    }

    public function show(Order $order, string $refund): RefundResource
    {
        // Find the refund under the authorized order //
        return new RefundResource(Refund::where('order_id', $order->id)->with('items')->findOrFail($refund));
    }
}
