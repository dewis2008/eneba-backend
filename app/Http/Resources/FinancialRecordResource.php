<?php

namespace App\Http\Resources;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinancialRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Expose the selected fields from either an Eloquent record or a query builder row //
        return $this->resource instanceof Model
            ? $this->resource->attributesToArray()
            : (array) $this->resource;
    }
}
