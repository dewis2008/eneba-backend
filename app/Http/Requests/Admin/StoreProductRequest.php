<?php

namespace App\Http\Requests\Admin;

class StoreProductRequest extends ProductRequest
{
    // Require the catalog fields needed to create a product //
    public function rules(): array
    {
        return $this->productRules(['required']);
    }
}
