<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListCatalogOffersRequest;
use App\Http\Requests\ListCatalogProductsRequest;
use App\Http\Resources\ProductResource;
use App\Http\Resources\PublicOfferResource;
use App\Models\Product;
use App\Support\ProductSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CatalogController
{
    public function index(ListCatalogProductsRequest $request, ProductSearch $search): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $products = Product::query()->active()->withCatalogPrice($filters['currency'] ?? 'EUR');

        foreach (['platform', 'region', 'edition'] as $field) {
            if (isset($filters[$field])) {
                $products->where("products.{$field}", $filters[$field]);
            }
        }

        if (isset($filters['min_price_minor'])) {
            $products->where('catalog_prices.price_minor', '>=', $filters['min_price_minor']);
        }

        if (isset($filters['max_price_minor'])) {
            $products->where('catalog_prices.price_minor', '<=', $filters['max_price_minor']);
        }

        if (isset($filters['q'])) {
            $search->apply($products, $filters['q']);
        }

        [$field, $direction] = explode('_', $filters['sort'] ?? 'name_asc');
        if ($field === 'price') {
            $products->orderByRaw('catalog_prices.price_minor is null')
                ->orderBy('catalog_prices.price_minor', $direction);
        }

        return ProductResource::collection(
            $products
                ->orderBy('products.name', $field === 'name' ? $direction : 'asc')
                ->orderBy('products.id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->appends($filters)
        );
    }

    // Look up a public product by its slug and active status //
    public function show(string $slug): ProductResource
    {
        return new ProductResource($this->activeProduct($slug));
    }

    public function offers(ListCatalogOffersRequest $request): AnonymousResourceCollection
    {
        // Use the active product resolved by the request //
        $product = $request->product();
        $filters = $request->validated();

        // Load sellable offers with the seller fields needed by the resource //
        $offers = $product->offers()
            ->sellable()
            ->with('seller:id,display_name,slug');

        // Keep the seller slug and search criteria on the same seller //
        if (isset($filters['seller']) || isset($filters['q'])) {
            $offers->whereHas('seller', function (Builder $seller) use ($filters): void {
                if (isset($filters['seller'])) {
                    $seller->where('slug', $filters['seller']);
                }

                if (isset($filters['q'])) {
                    $seller->search($filters['q']);
                }
            });
        }

        // Apply price bounds within the validated currency //
        if (isset($filters['currency'])) {
            $offers->where('currency', $filters['currency']);
        }

        if (isset($filters['min_price_minor'])) {
            $offers->where('price_minor', '>=', (int) $filters['min_price_minor']);
        }

        if (isset($filters['max_price_minor'])) {
            $offers->where('price_minor', '<=', (int) $filters['max_price_minor']);
        }

        // Sort by price within each currency and keep the filters in page links //
        return PublicOfferResource::collection(
            $offers
                ->orderBy('currency')
                ->orderBy('price_minor')
                ->orderBy('id')
                ->paginate((int) ($filters['per_page'] ?? 20))
                ->appends($filters)
        );
    }

    private function activeProduct(string $slug): Product
    {
        return Product::query()
            ->active()
            ->where('slug', $slug)
            ->firstOrFail();
    }
}
