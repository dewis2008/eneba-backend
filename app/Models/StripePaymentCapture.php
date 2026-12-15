<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'payment_id', 'order_id', 'payment_event_id', 'stripe_intent_id', 'amount_minor', 'currency',
    'captured_at', 'reconciliation_reason',
])]
class StripePaymentCapture extends Model
{
    public const UPDATED_AT = null;

    // Limit automatic refunds to unused late and additional captures //
    public const REVERSIBLE_REASONS = ['late_capture', 'additional_capture'];

    public function refund(): HasOne
    {
        return $this->hasOne(Refund::class);
    }
}
