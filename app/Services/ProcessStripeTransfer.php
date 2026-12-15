<?php

namespace App\Services;

use App\Models\PaymentEvent;
use App\Models\Payout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProcessStripeTransfer
{
    public function __construct(private SettleStripeTransfer $settlement) {}

    public function handle(int $eventId): void
    {
        // Resolve the payout through Stripe metadata before applying the receipt to the seller ledger //
        DB::transaction(function () use ($eventId) {
            $event = PaymentEvent::lockForUpdate()->findOrFail($eventId);

            if ($event->status !== PaymentEvent::RECEIVED) {
                return;
            }

            $receipt = $event->payload['data']['object'] ?? null;
            $reference = $receipt['metadata']['transfer_ref'] ?? null;
            $payout = is_array($receipt) && is_string($reference) && Str::isUuid($reference)
                ? Payout::where('provider', Payout::PROVIDER)->where('request_key', $reference)->first()
                : null;
            $accepted = $payout !== null && $this->settlement->record($payout, $receipt);

            $event->update([
                'status' => $accepted ? PaymentEvent::PROCESSED : PaymentEvent::IGNORED,
                'payout_id' => $accepted ? $payout->id : null,
                'processed_at' => now(),
            ]);
        }, attempts: 5);
    }
}
