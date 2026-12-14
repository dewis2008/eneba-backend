<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListCatalogOffersRequest;
use App\Http\Requests\ListCatalogProductsRequest;
use App\Http\Resources\ProductResource;
use App\Http\Resources\PublicOfferResource;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CatalogController
{
    public function index(ListCatalogProductsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();

        $products = Product::active()->orderBy('name')->orderBy('id');

        if (isset($filters['platform'])) {
            $products->onPlatform($filters['platform']);
        }

        foreach (['region', 'edition'] as $field) {
            if (isset($filters[$field])) {
                $products->where($field, $filters[$field]);
            }
        }

        if (isset($filters['q'])) {
            $products->search($filters['q']);
        }

        return ProductResource::collection($products->paginate((int) ($filters['per_page'] ?? 20))->appends($filters));
    }

    public function show(string $slug): ProductResource
    {
        return new ProductResource($this->activeProduct($slug));
    }

    public function offers(ListCatalogOffersRequest $request): AnonymousResourceCollection
    {
        $product = $request->product();
        $filters = $request->validated();

        $offers = $product->offers()->sellable()->with('seller:id,display_name,slug')
            ->orderBy('currency')->orderBy('price_minor')->orderBy('id');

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

        if (isset($filters['currency'])) {
            $offers->where('currency', $filters['currency']);
        }

        if (isset($filters['min_price_minor'])) {
            $offers->where('price_minor', '>=', (int) $filters['min_price_minor']);
        }

        if (isset($filters['max_price_minor'])) {
            $offers->where('price_minor', '<=', (int) $filters['max_price_minor']);
        }

        return PublicOfferResource::collection($offers->paginate((int) ($filters['per_page'] ?? 20))->appends($filters));
    }

    private function activeProduct(string $slug): Product
    {
        return Product::active()->where('slug', $slug)->firstOrFail();
    }
}
