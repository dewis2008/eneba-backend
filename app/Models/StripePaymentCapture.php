<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'payment_id', 'order_id', 'payment_event_id', 'stripe_intent_id', 'amount_minor', 'currency',
    'captured_at', 'reconciliation_reason',
])]
class StripePaymentCapture extends Model
{
    public const UPDATED_AT = null;

    public const REVERSIBLE_REASONS = ['late_capture', 'additional_capture', 'reservation_unavailable'];

    protected function casts(): array
    {
        return ['reversal_started_at' => 'immutable_datetime'];
    }
}
