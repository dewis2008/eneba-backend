<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProductResource;
use App\Models\HomepageBlock;
use App\Models\Product;
use Illuminate\Http\JsonResponse;

class HomepageController
{
    public function __invoke(): JsonResponse
    {
        $blocks = HomepageBlock::orderBy('position')->orderBy('id')->get();
        $products = Product::query()->active()->withCatalogPrice('EUR')
            ->whereIn('products.slug', $blocks->pluck('product_slugs')->collapse()->unique()->values())
            ->get()->keyBy('slug');
        $underTen = $blocks->contains('slug', 'under-ten')
            ? Product::query()->active()->withCatalogPrice('EUR')
                ->where('catalog_prices.price_minor', '<', 1000)
                ->orderBy('catalog_prices.price_minor')->orderBy('products.id')->get()
            : collect();

        return response()->json(['data' => $blocks->map(fn (HomepageBlock $block) => [
            ...$block->only(['id', 'slug', 'title', 'description', 'position']),
            'products' => ProductResource::collection($block->slug === 'under-ten'
                ? $underTen
                : collect($block->product_slugs)->map(fn (string $slug) => $products->get($slug))->filter()->values()),
        ])]);
    }
}
