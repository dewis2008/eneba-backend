<?php

namespace App\Models;

use App\Enums\RefundStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'payment_id', 'order_id', 'provider_refund_id', 'request_key', 'status', 'amount_minor', 'reason',
    'refunded_at', 'idempotency_key_hash', 'request_hash', 'submission_started_at', 'stripe_payment_capture_id',
])]
#[Hidden(['request_key', 'idempotency_key_hash', 'request_hash', 'submission_started_at'])]
class Refund extends Model
{
    protected function casts(): array
    {
        return [
            'status' => RefundStatus::class,
            'refunded_at' => 'immutable_datetime',
            'submission_started_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function stripeCapture(): BelongsTo
    {
        return $this->belongsTo(StripePaymentCapture::class, 'stripe_payment_capture_id');
    }

    public function stripeIntentId(): string
    {
        // Use the unused capture's own PaymentIntent when the refund reverses that capture //
        return $this->stripeCapture?->stripe_intent_id ?? $this->payment->provider_payment_id;
    }

    public function currency(): string
    {
        // Use the currency of the actual capture being refunded //
        return $this->stripeCapture?->currency ?? $this->payment->currency;
    }

    public function items(): HasMany
    {
        return $this->hasMany(RefundItem::class);
    }
}
