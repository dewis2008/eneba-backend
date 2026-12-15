<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListOrdersRequest;
use App\Http\Resources\SellerOrderResource;
use App\Models\Seller;
use App\Models\SellerOrder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SellerOrdersController
{
    public function index(ListOrdersRequest $request, Seller $seller): AnonymousResourceCollection
    {
        // Load only this seller's order groups and the data needed by the response //
        $orders = SellerOrder::where('seller_id', $seller->id)
            ->with(['items', 'order:id,status,currency,fulfilled_at'])
            ->orderByDesc('id')
            ->paginate((int) $request->validated('per_page', 20))
            ->appends($request->validated());

        return SellerOrderResource::collection($orders);
    }
}
