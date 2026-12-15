<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'provider', 'provider_payment_id', 'request_key', 'status', 'amount_minor', 'currency', 'paid_at',
])]
#[Hidden(['request_key', 'checkout_url'])]
class Payment extends Model
{
    public const SIMULATED = 'simulated';

    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'paid_at' => 'immutable_datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
