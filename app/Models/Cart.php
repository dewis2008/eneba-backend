<?php

namespace App\Models;

use App\Policies\BuyerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Apply buyer ownership rules to cart reads //
#[UsePolicy(BuyerResourcePolicy::class)]
#[Fillable(['user_id'])]
class Cart extends Model
{
    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }
}
