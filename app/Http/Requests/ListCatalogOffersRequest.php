<?php

namespace App\Http\Requests;

use App\Models\Product;
use App\Support\CatalogFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListCatalogOffersRequest extends FormRequest
{
    private ?Product $product = null;

    public function rules(): array
    {
        $this->product();

        return [
            ...CatalogFilters::RULES,
            'seller' => ['sometimes', 'required', 'string', 'max:180'],
            'currency' => ['required_with:min_price_minor,max_price_minor', 'filled', 'regex:/\A[A-Z]{3}\z/'],
            'min_price_minor' => ['sometimes', 'integer', 'min:0'],
            'max_price_minor' => [
                'sometimes', 'integer', 'min:0', Rule::when($this->has('min_price_minor'), 'gte:min_price_minor'),
            ],
        ];
    }

    public function product(): Product
    {
        return $this->product ??= Product::active()->where('slug', $this->route('slug'))->firstOrFail();
    }
}
