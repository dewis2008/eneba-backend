<?php

namespace App\Http\Resources;

use App\Models\Cart;
use App\Models\CartItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Cart */
class CartResource extends JsonResource
{
    // Return cart lines in ID order using the offer's current price and currency //
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'items' => $this->items->sortBy('id')->values()->map(fn (CartItem $item) => [
                'id' => $item->id,
                'offer_id' => $item->offer_id,
                'product_name' => $item->offer->product->name,
                'product_image_url' => $item->offer->product->image_url,
                'seller_name' => $item->offer->seller->display_name,
                'quantity' => $item->quantity,
                'unit_price_minor' => $item->offer->price_minor,
                'currency' => $item->offer->currency,
            ]),
        ];
    }
}
