<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ProductStatus;
use App\Http\Requests\Admin\ListProductsRequest;
use App\Http\Requests\Admin\StoreProductRequest;
use App\Http\Requests\Admin\UpdateProductRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Services\UpdateProduct;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class ProductController
{
    public function index(ListProductsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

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

    public function store(StoreProductRequest $request): ProductResource
    {
        $fields = $request->validated();

        try {
            $product = Product::create($fields);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('validation.unique', ['attribute' => 'slug'])]);
        }

        return new ProductResource($product);
    }

    public function update(UpdateProductRequest $request, UpdateProduct $updateProduct): ProductResource
    {
        return new ProductResource($updateProduct->handle($request->product(), $request->validated()));
    }

    public function destroy(string $product): Response
    {
        $record = Product::findOrFail($product);
        Product::whereKey($record->id)->where('is_active', true)->update(['is_active' => false]);

        return response()->noContent();
    }
}
