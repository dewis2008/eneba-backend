<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\CheckoutOrderResource;
use App\Services\CreateOrder;
use Illuminate\Http\JsonResponse;

class OrderController
{
    public function store(StoreOrderRequest $request, CreateOrder $createOrder): JsonResponse
    {
        $order = $createOrder->handle($request->user(), $request->validated('quote_token'), $request->validated('idempotency_key'));

        // Return the same status for a new order and a matching retry //
        return (new CheckoutOrderResource($order))->response()->setStatusCode(201);
    }
}
