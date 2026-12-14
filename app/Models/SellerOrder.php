<?php

namespace App\Models;

use App\Policies\SellerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['seller_id', 'seller_name'])]
#[UsePolicy(SellerResourcePolicy::class)]
class SellerOrder extends Model
{
    // Load only the items assigned to this seller's part of the order //
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // Resolve the seller used to authorize access to this part of an order //
    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
