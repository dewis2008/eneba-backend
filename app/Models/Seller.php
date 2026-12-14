<?php

namespace App\Models;

use App\Policies\SellerResourcePolicy;
use App\Support\CatalogFilters;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['display_name', 'slug', 'status'])]
#[Hidden(['payout_provider', 'provider_account_id'])]
#[UsePolicy(SellerResourcePolicy::class)]
class Seller extends Model
{
    public const PENDING = 'pending';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const ARCHIVED = 'archived';

    protected $attributes = ['status' => self::PENDING];

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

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
