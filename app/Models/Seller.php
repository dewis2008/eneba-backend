<?php

namespace App\Models;

use App\Policies\SellerResourcePolicy;
use App\Support\CatalogFilters;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Hidden(['payout_provider', 'provider_account_id'])]
#[UsePolicy(SellerResourcePolicy::class)]
class Seller extends Model
{
    public const ACTIVE = 'active';

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', self::ACTIVE);
    }

    #[Scope]
    protected function search(Builder $query, string $term): void
    {
        $pattern = CatalogFilters::pattern($term);

        $query->where(fn (Builder $search) => $search
            ->whereLike('display_name', $pattern)
            ->orWhereLike('slug', $pattern));
    }
}
