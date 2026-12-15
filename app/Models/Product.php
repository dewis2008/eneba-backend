<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'slug', 'description', 'platform', 'region', 'edition', 'image_url', 'is_active'])]
class Product extends Model
{
    // Default new products to visible in the catalog //
    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    #[Scope]
    protected function onPlatform(Builder $query, string $platform): void
    {
        $query->where('platform', $platform);
    }

    #[Scope]
    protected function withCatalogPrice(Builder $query, string $currency): void
    {
        $prices = Offer::query()->sellable()->where('currency', $currency)
            ->selectRaw('product_id, min(price_minor) as price_minor')
            ->groupBy('product_id');

        $query->leftJoinSub($prices, 'catalog_prices', 'catalog_prices.product_id', '=', 'products.id')
            ->select('products.*', 'catalog_prices.price_minor')
            ->selectRaw('? as currency', [$currency]);
    }
}
