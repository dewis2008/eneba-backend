<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'seller_id', 'provider', 'provider_account_id', 'provider_payout_id', 'request_key',
    'status', 'amount_minor', 'currency', 'paid_at', 'submission_started_at',
])]
class Payout extends Model
{
    public const PROVIDER = 'stripe';

    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const REVERSED = 'reversed';

    // Stop automatic retries before Stripe can discard the idempotency key.
    public const RETRY_HOURS = 23;

    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'submission_started_at' => 'datetime'];
    }
}
