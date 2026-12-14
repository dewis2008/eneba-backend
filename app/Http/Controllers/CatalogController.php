<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProductResource;
use App\Http\Resources\PublicOfferResource;
use App\Models\Product;
use App\Support\CatalogFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class CatalogController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            ...CatalogFilters::RULES,
            'platform' => ['sometimes', 'required', 'string', 'max:50'],
            'region' => ['sometimes', 'required', 'string', 'max:50'],
            'edition' => ['sometimes', 'required', 'string', 'max:100'],
        ]);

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

    public function offers(Request $request, string $slug): AnonymousResourceCollection
    {
        $product = $this->activeProduct($slug);
        $filters = $request->validate([
            ...CatalogFilters::RULES,
            'seller' => ['sometimes', 'required', 'string', 'max:180'],
            'currency' => ['required_with:min_price_minor,max_price_minor', 'filled', 'regex:/\A[A-Z]{3}\z/'],
            'min_price_minor' => ['sometimes', 'integer', 'min:0'],
            'max_price_minor' => [
                'sometimes', 'integer', 'min:0', Rule::when($request->has('min_price_minor'), 'gte:min_price_minor'),
            ],
        ]);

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
