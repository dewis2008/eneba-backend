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
        // Get validated data //
        $filters = $request->validated();

        // Starting query building //
        $products = Product::query();

        // Apply search filter if a search query (q) is provided //
        if (isset($filters['q'])) {
            $products->search($filters['q']);
        }

        // Checking if status passed by user //
        if (isset($filters['status'])) {
            $products->where(
                'is_active',
                ProductStatus::from($filters['status']) === ProductStatus::Active
            );
        }

        // Return filtered results //
        return ProductResource::collection(
            $products
                ->orderBy('name')
                ->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->appends($filters)
        );
    }

    // Use Route Model Binding to return one product //
    public function show(Product $product): ProductResource
    {
        return new ProductResource($product);
    }

    public function store(StoreProductRequest $request): ProductResource
    {
        try {
            // Create a new product using validated request data //
            $product = Product::create($request->validated());
        } catch (UniqueConstraintViolationException) {
            // Convert a database unique constraint violation in to user friendly validation error //
            throw ValidationException::withMessages([
                'slug' => __('validation.unique', [
                    'attribute' => 'slug',
                ]),
            ]);
        }

        // Return newly created product as a JSON response //
        return new ProductResource($product);
    }

    public function update(
        UpdateProductRequest $request,
        UpdateProduct $updateProduct
    ): ProductResource {
        // Update the existing product using the service class //
        $product = $updateProduct->handle(
            // Get product that needs to be updated //
            $request->product(),
            // Get validated data from the request //
            $request->validated()
        );

        // Return updated product as a JSON response //
        return new ProductResource($product);
    }

    public function destroy(Product $product): Response
    {
        // Start building the product query //
        Product::query()
            // Find product by its primary key //
            ->whereKey($product->getKey())
            // Only update product if its is active //
            ->where('is_active', true)
            // Deactivate the product instead of deleting it //
            ->update(['is_active' => false]);

        // Return a 204 response without a response body //
        return response()->noContent();
    }
}
