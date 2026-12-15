<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Refund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProcessStripeRefund
{
    public function __construct(private ApplyStripeRefund $updates) {}

    public function handle(int $eventId): void
    {
        // Resolve the refund using the local reference carried in the signed provider event //
        DB::transaction(function () use ($eventId): void {
            $event = PaymentEvent::lockForUpdate()->findOrFail($eventId);

            if ($event->status !== PaymentEvent::RECEIVED) {
                return;
            }

            $snapshot = $event->payload['data']['object'] ?? [];
            $created = $event->payload['created'] ?? null;
            $ref = $snapshot['metadata']['refund_ref'] ?? null;
            $refund = is_string($ref) && Str::isUuid($ref) ? Refund::where('request_key', $ref)->first() : null;
            $handled = $event->provider === Payment::STRIPE && $refund !== null
                && is_int($created) && $created > 0 && $created <= now()->addMinutes(5)->timestamp
                && $this->updates->handle($refund, $snapshot, Carbon::createFromTimestampUTC($created));

            $event->update([
                'payment_id' => $handled ? $refund->payment_id : null,
                'status' => $handled ? PaymentEvent::PROCESSED : PaymentEvent::IGNORED,
                'processed_at' => now(),
            ]);
        }, attempts: 5);
    }
}
