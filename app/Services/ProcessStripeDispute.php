<?php

namespace App\Services;

use App\Jobs\ReconcileStripeDispute;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\StripePaymentCapture;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ProcessStripeDispute
{
    public function __construct(private StoreStripeDispute $disputes) {}

    public function handle(int $eventId): void
    {
        // Lock the stored event and associate the dispute with the matching Stripe payment intent //
        DB::transaction(function () use ($eventId): void {
            $event = PaymentEvent::lockForUpdate()->findOrFail($eventId);

            if ($event->status !== PaymentEvent::RECEIVED) {
                return;
            }

            $snapshot = $event->payload['data']['object'] ?? [];
            $created = $event->payload['created'] ?? null;
            $intent = StoreStripeDispute::intentId($snapshot);
            $dispute = null;

            if ($event->provider === Payment::STRIPE && $intent !== null && is_int($created)
                && $created > 0 && $created <= now()->addMinutes(5)->timestamp) {
                $capturePaymentId = StripePaymentCapture::where('stripe_intent_id', $intent)->value('payment_id');
                $query = Payment::where('provider', Payment::STRIPE);

                $payment = ($capturePaymentId === null
                    ? $query->where('provider_payment_id', $intent)
                    : $query->whereKey($capturePaymentId))->lockForUpdate()->first();

                if ($payment !== null) {
                    $dispute = $this->disputes->apply($payment, $snapshot, Carbon::createFromTimestampUTC($created));

                    if ($dispute?->needs_reconciliation) {
                        ReconcileStripeDispute::dispatch($dispute->id)->afterCommit();
                    }
                }
            }

            $event->update([
                'payment_id' => $dispute?->payment_id,
                'status' => $dispute === null ? PaymentEvent::IGNORED : PaymentEvent::PROCESSED,
                'processed_at' => now(),
            ]);
        }, attempts: 5);
    }
}
