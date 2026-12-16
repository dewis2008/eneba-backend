<?php

namespace App\Http\Controllers;

use App\Enums\ProductKeyStatus;
use App\Http\Requests\ListOrdersRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Http\Resources\CheckoutOrderResource;
use App\Models\Order;
use App\Services\CreateOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController
{
    public function index(ListOrdersRequest $request): AnonymousResourceCollection
    {
        // Only load sold key metadata for orders belonging to the signed-in buyer //
        $orders = Order::where('user_id', $request->user()->id)
            ->with(['sellerOrders.items.offer.product', 'sellerOrders.items.keys' => fn ($keys) => $keys
                ->where('status', ProductKeyStatus::Sold)
                ->select('id', 'order_item_id', 'revealed_at')
                ->orderBy('id')])
            ->orderByDesc('id')
            ->paginate((int) $request->validated('per_page', 20))
            ->appends($request->validated());

        return CheckoutOrderResource::collection($orders);
    }

    public function store(StoreOrderRequest $request, CreateOrder $createOrder): JsonResponse
    {
        $order = $createOrder->handle($request->user(), $request->validated('quote_token'), $request->validated('idempotency_key'));

        // Return the same status for a new order and a matching retry //
        return (new CheckoutOrderResource($order))->response()->setStatusCode(201);
    }
}
