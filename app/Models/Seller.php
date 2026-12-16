<?php

namespace App\Models;

use App\Enums\SellerStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['display_name', 'slug', 'status'])]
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
}
