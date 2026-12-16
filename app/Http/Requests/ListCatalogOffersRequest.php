<?php

namespace App\Http\Requests;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

class ListCatalogOffersRequest extends FormRequest
{
    private ?Product $product = null;

    public function rules(): array
    {
        $this->product();

        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    public function product(): Product
    {
        return $this->product ??= Product::query()
            ->active()
            ->where('slug', $this->route('slug'))
            ->firstOrFail();
    }
}
