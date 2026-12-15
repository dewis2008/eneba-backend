<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'order_item_id', 'order_id', 'seller_id', 'merchandise_minor', 'tax_minor', 'buyer_fee_minor',
    'seller_debit_minor', 'commission_reversal_minor',
])]
class RefundItem extends Model
{
    public function orderItem(): BelongsTo
    {
        // Connect this refund allocation to the original purchase line //
        return $this->belongsTo(OrderItem::class);
    }
}
