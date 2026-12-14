<?php

namespace App\Http\Requests\Admin;

use App\Models\Product;

class UpdateProductRequest extends ProductRequest
{
    private ?Product $product = null;

    // Validate required catalog fields only when they are present in the patch //
    public function rules(): array
    {
        return $this->productRules(['sometimes', 'required'], $this->product());
    }

    public function product(): Product
    {
        // Cache the product so validation and the controller use the same record //
        return $this->product ??= Product::query()->findOrFail($this->route('product'));
    }
}
