<?php

namespace App\Http\Resources;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductResource extends JsonResource
{
    // Expose catalog fields including the active flag used by administrators //
    public function toArray(Request $request): array
    {
        return $this->only(['id', 'name', 'slug', 'description', 'platform', 'region', 'edition', 'image_url', 'is_active']);
    }
}
