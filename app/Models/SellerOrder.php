<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['seller_id', 'seller_name'])]
class SellerOrder extends Model
{
    // Load only the items assigned to this seller's part of the order //
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
