<?php

namespace App\Http\Requests;

use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;

class ListCatalogProductsRequest extends FormRequest
{
    // Combine shared search and page rules with public catalog filters //
    public function rules(): array
    {
        return [
            ...CatalogFilters::RULES,
            'platform' => ['sometimes', 'required', 'string', 'max:50'],
            'region' => ['sometimes', 'required', 'string', 'max:50'],
            'edition' => ['sometimes', 'required', 'string', 'max:100'],
            'platforms' => ['sometimes', 'array', 'min:1'],
            'platforms.*' => ['required', 'string', 'max:50'],
            'regions' => ['sometimes', 'array', 'min:1'],
            'regions.*' => ['required', 'string', 'max:50'],
            'editions' => ['sometimes', 'array', 'min:1'],
            'editions.*' => ['required', 'string', 'max:100'],
            'sort' => ['sometimes', 'required', 'in:name_asc,name_desc,price_asc,price_desc'],
            'currency' => ['sometimes', 'required', 'string', 'size:3', 'regex:/\A[A-Z]{3}\z/'],
            'min_price_minor' => ['sometimes', 'integer', 'min:0'],
            'max_price_minor' => ['sometimes', 'integer', 'min:0', ...($this->has('min_price_minor') ? ['gte:min_price_minor'] : [])],
        ];
    }
}
