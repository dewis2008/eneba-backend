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

        return response()->json(['data' => $blocks->map(fn (HomepageBlock $block) => [
            ...$block->only(['id', 'slug', 'title', 'description', 'position']),
            'products' => ProductResource::collection(collect($block->product_slugs)
                ->map(fn (string $slug) => $products->get($slug))->filter()->values()),
        ])]);
    }
}
