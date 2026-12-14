<?php

namespace App\Http\Requests\Admin;

use App\Enums\ProductStatus;
use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListProductsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            ...CatalogFilters::RULES,
            'status' => ['sometimes', 'required', Rule::enum(ProductStatus::class)],
        ];
    }
}
