<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'provider', 'provider_account_ref', 'provider_event_id', 'event_type', 'status', 'payload',
    'payment_id', 'payout_id', 'processed_at',
])]
#[Hidden(['payload'])]
class PaymentEvent extends Model
{
    public const RECEIVED = 'received';

    public const PROCESSED = 'processed';

    public const IGNORED = 'ignored';

    protected function casts(): array
    {
        // Encrypt the stored provider body while keeping it available for replay //
        return ['payload' => 'encrypted:array'];
    }
}
