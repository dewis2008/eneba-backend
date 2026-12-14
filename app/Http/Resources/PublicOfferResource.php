<?php

namespace App\Http\Resources;

use App\Models\Offer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Offer */
class PublicOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...$this->only(['id', 'price_minor', 'currency']),
            'seller' => $this->seller->only(['id', 'display_name', 'slug']),
        ];
    }
}
