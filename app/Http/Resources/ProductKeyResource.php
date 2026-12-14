<?php

namespace App\Http\Resources;

use App\Models\ProductKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProductKey */
class ProductKeyResource extends JsonResource
{
    // Expose inventory metadata while keeping key values and fingerprints private //
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'status' => $this->status->value];
    }
}
