<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['offer_id', 'quantity'])]
class CartItem extends Model
{
    // Read current pricing from the offer attached to this cart line //
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }
}
