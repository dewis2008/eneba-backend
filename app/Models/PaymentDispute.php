<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'payment_id', 'provider_dispute_id', 'stripe_intent_id', 'status', 'provider_status', 'amount_minor',
    'fee_minor', 'currency', 'fee_currency', 'opened_at', 'resolved_at', 'provider_observed_at',
    'needs_reconciliation', 'overlap_refund_ids',
])]
class PaymentDispute extends Model
{
    public const OPEN = 'open';

    public const WON = 'won';

    public const LOST = 'lost';

    public const VOID = 'void';

    // Identify disputes that may post a chargeback or overlap a pending refund //
    public const FORMAL_STATUSES = [
        'needs_response', 'under_review', 'appeal_needs_response', 'appeal_under_review', 'won', 'lost',
    ];

    protected function casts(): array
    {
        return [
            'needs_reconciliation' => 'boolean',
            'overlap_refund_ids' => 'array',
            'provider_observed_at' => 'immutable_datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function holds(): HasMany
    {
        // Track which sellers have transfers paused by this dispute //
        return $this->hasMany(SellerTransferHold::class);
    }
}
