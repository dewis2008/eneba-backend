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
        ];
    }
}
