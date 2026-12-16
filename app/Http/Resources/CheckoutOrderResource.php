<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductKey;
use App\Models\SellerOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class CheckoutOrderResource extends JsonResource
{
    // Return the reservation deadline and the saved order details grouped by seller //
    public function toArray(Request $request): array
    {
        return [
            ...$this->only(['id', 'currency', 'total_minor']),
            'status' => $this->status->value,
            'fulfilled_at' => $this->fulfilled_at?->toISOString(),
            'expires_at' => $this->expires_at->toISOString(),
            'seller_orders' => $this->sellerOrders->sortBy('id')->values()->map(fn (SellerOrder $group) => [
                ...$group->only(['id', 'seller_id', 'seller_name']),
                'items' => $group->items->sortBy('id')->values()->map(fn (OrderItem $item) => [
                    ...$item->only(['id', 'offer_id', 'product_name', 'platform', 'region', 'edition', 'quantity', 'unit_price_minor']),
                    ...($item->relationLoaded('offer') ? ['product_image_url' => $item->offer?->product?->image_url] : []),
                    ...($this->status === OrderStatus::Fulfilled && $item->relationLoaded('keys') ? [
                        'keys' => $item->keys->map(fn (ProductKey $key) => [
                            'id' => $key->id,
                            'revealed_at' => $key->revealed_at?->toISOString(),
                        ]),
                    ] : []),
                ]),
            ]),
        ];
    }
}
