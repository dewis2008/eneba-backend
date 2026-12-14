<?php

namespace App\Models;

use App\Enums\SellerStatus;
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
    // Start new sellers in the pending state //
    protected $attributes = ['status' => SellerStatus::Pending->value];

    protected function casts(): array
    {
        return ['status' => SellerStatus::class];
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('status', SellerStatus::Active);
    }

    // Use the same literal text search for seller names and slugs //
    #[Scope]
    protected function search(Builder $query, string $term): void
    {
        CatalogFilters::search($query, $term, 'display_name', 'slug');
    }
}
