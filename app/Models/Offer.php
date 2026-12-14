<?php

namespace App\Models;

use App\Policies\SellerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;

#[Fillable(['price_minor', 'currency', 'status'])]
#[UsePolicy(SellerResourcePolicy::class)]
class Offer extends Model
{
    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const ARCHIVED = 'archived';

    protected $attributes = ['status' => self::DRAFT, 'currency' => 'EUR'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    #[Scope]
    protected function sellable(Builder $query): void
    {
        $query->where('status', self::ACTIVE)
            ->whereHas('product', fn (Builder $product) => $product->active())
            ->whereHas('seller', fn (Builder $seller) => $seller->active())
            ->whereExists(fn (QueryBuilder $keys) => $keys
                ->select('product_keys.id')
                ->from('product_keys')
                ->whereColumn('product_keys.offer_id', 'offers.id')
                ->where('product_keys.status', 'available')
                ->whereNull('product_keys.order_item_id'));
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
