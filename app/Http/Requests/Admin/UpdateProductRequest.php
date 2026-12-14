<?php

namespace App\Http\Requests\Admin;

use App\Models\Product;

class UpdateProductRequest extends ProductRequest
{
    private ?Product $product = null;

    public function rules(): array
    {
        return $this->productRules(['sometimes', 'required'], $this->product());
    }

    public function product(): Product
    {
        return $this->product ??= Product::findOrFail($this->route('product'));
    }
}
