<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// Keep product and pricing details as they were at checkout //
#[Fillable([
    'order_id', 'offer_id', 'seller_id', 'product_name', 'platform', 'region', 'edition', 'quantity',
    'unit_price_minor', 'discount_minor', 'tax_minor', 'buyer_fee_minor', 'commission_minor', 'seller_proceeds_minor',
])]
class OrderItem extends Model
{
    public function keys(): HasMany
    {
        return $this->hasMany(ProductKey::class);
    }
}
