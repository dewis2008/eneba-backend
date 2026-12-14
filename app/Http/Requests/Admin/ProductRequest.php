<?php

namespace App\Http\Requests\Admin;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class ProductRequest extends FormRequest
{
    // Use the caller's required-field rules and exclude the current product from slug uniqueness //
    protected function productRules(array $required, ?Product $product = null): array
    {
        return [
            'name' => [...$required, 'string', 'max:255'],
            'slug' => [
                ...$required,
                'alpha_dash:ascii',
                'lowercase',
                'max:255',
                Rule::unique(Product::class)->ignore($product?->id),
            ],
            'description' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'platform' => [...$required, 'string', 'max:50'],
            'region' => [...$required, 'string', 'max:50'],
            'edition' => [...$required, 'string', 'max:100'],
            'image_url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
