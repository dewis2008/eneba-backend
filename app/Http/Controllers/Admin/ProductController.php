<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductStatus;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\ProductKeyInventory;
use App\Support\CatalogFilters;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            ...CatalogFilters::RULES,
            'status' => ['sometimes', 'required', Rule::enum(ProductStatus::class)],
        ]);

        $products = Product::orderBy('name')->orderBy('id');

        if (isset($filters['q'])) {
            $products->search($filters['q']);
        }

        if (isset($filters['status'])) {
            $products->where('is_active', ProductStatus::from($filters['status']) === ProductStatus::Active);
        }

        return ProductResource::collection($products->paginate((int) ($filters['per_page'] ?? 20))->appends($filters));
    }

    public function show(string $product): ProductResource
    {
        return new ProductResource(Product::findOrFail($product));
    }

    public function store(Request $request): ProductResource
    {
        return $this->saveProduct($request, new Product);
    }

    public function update(Request $request, string $product): ProductResource
    {
        return DB::transaction(
            fn () => $this->saveProduct($request, Product::lockForUpdate()->findOrFail($product)),
            attempts: 3,
        );
    }

    public function destroy(string $product): Response
    {
        $record = Product::findOrFail($product);
        Product::whereKey($record->id)->where('is_active', true)->update(['is_active' => false]);

        return response()->noContent();
    }

    private function saveProduct(Request $request, Product $product): ProductResource
    {
        $required = $product->exists ? ['sometimes', 'required'] : ['required'];
        $fields = $request->validate([
            'name' => [...$required, 'string', 'max:255'],
            'slug' => [...$required, 'alpha_dash:ascii', 'lowercase', 'max:255', Rule::unique(Product::class)->ignore($product->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:16000'],
            'platform' => [...$required, 'string', 'max:50'],
            'region' => [...$required, 'string', 'max:50'],
            'edition' => [...$required, 'string', 'max:100'],
            'image_url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $product->fill($fields);

        if ($product->exists && $product->isDirty('platform')
            && ProductKeyInventory::platformIdentifier($product->getOriginal('platform')) !== ProductKeyInventory::platformIdentifier($product->platform)
            && $product->offers()->has('keys')->exists()) {
            abort(409, 'The platform cannot change after keys have been added.');
        }

        try {
            $product->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('validation.unique', ['attribute' => 'slug'])]);
        }

        return new ProductResource($product);
    }
}
