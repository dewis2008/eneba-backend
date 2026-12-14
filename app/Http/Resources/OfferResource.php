<?php

namespace App\Http\Resources;

use App\Models\Offer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Offer */
class OfferResource extends JsonResource
{
    // Expose the offer fields used by the seller dashboard //
    public function toArray(Request $request): array
    {
        return $this->only(['id', 'seller_id', 'product_id', 'price_minor', 'currency', 'status']);
    }
}
