<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'provider', 'provider_payment_id', 'request_key', 'status', 'amount_minor', 'currency', 'paid_at',
    'checkout_session_id', 'checkout_url', 'checkout_closed_at',
])]
#[Hidden(['request_key', 'checkout_url'])]
class Payment extends Model
{
    public const STRIPE = 'stripe';

    protected function casts(): array
    {
        // Convert the payment state and Checkout timestamps before the worker compares them //
        return [
            'status' => PaymentStatus::class,
            'checkout_submission_started_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'checkout_closed_at' => 'immutable_datetime',
        ];
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(PaymentDispute::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
