<?php

namespace App\Http\Resources;

use App\Models\OrderItem;
use App\Models\SellerOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SellerOrder */
class SellerOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Show the seller's own line snapshots and proceeds for this order group //
        return [
            ...$this->only(['id', 'seller_id', 'seller_name', 'order_id']),
            'status' => $this->order->status,
            'currency' => $this->order->currency,
            'fulfilled_at' => $this->order->fulfilled_at?->toISOString(),
            'items' => $this->items->sortBy('id')->values()->map(fn (OrderItem $item) => $item->only([
                'id', 'offer_id', 'product_name', 'platform', 'region', 'edition', 'quantity',
                'unit_price_minor', 'seller_proceeds_minor',
            ])),
        ];
    }
}
