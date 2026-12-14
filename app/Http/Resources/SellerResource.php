<?php

namespace App\Http\Resources;

use App\Models\Seller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Seller */
class SellerResource extends JsonResource
{
    // Expose catalog management fields while keeping payout details private //
    public function toArray(Request $request): array
    {
        return $this->only(['id', 'owner_user_id', 'display_name', 'slug', 'status']);
    }
}
