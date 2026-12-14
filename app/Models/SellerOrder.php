<?php

namespace App\Models;

use App\Policies\SellerResourcePolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[UsePolicy(SellerResourcePolicy::class)]
class SellerOrder extends Model
{
    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
