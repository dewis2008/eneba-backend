<?php

namespace App\Http\Requests;

use App\Enums\OfferStatus;
use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSellerOffersRequest extends FormRequest
{
    // Combine shared search and page rules with exact product and status filters //
    public function rules(): array
    {
        return [
            ...CatalogFilters::RULES,
            'product_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'required', Rule::enum(OfferStatus::class)],
        ];
    }
}
