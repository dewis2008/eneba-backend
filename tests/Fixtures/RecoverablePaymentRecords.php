<?php

namespace Tests\Fixtures;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait RecoverablePaymentRecords
{
    use CatalogRecords;

    private function reservedPayment(string $slug, int $hoursOld = 0): Payment
    {
        // Build a pending attempt and key reservation with an adjustable submission age //
        $started = now()->subHours($hoursOld);
        $expires = $started->copy()->addMinutes(15);
        $seller = $this->createSeller($slug);
        $offer = $this->createOffer($this->createProduct($slug), $seller);
        $history = $this->createOrderHistory($offer, $seller, User::factory()->create());
        DB::table('orders')->where('id', $history['order'])->update(['status' => 'pending', 'expires_at' => $expires]);
        $this->addKey($offer, ['status' => 'reserved', 'order_item_id' => $history['item'], 'reserved_until' => $expires]);

        return Payment::forceCreate([
            'order_id' => $history['order'], 'provider' => Payment::STRIPE, 'request_key' => (string) Str::uuid(),
            'status' => 'pending', 'amount_minor' => 1000, 'currency' => 'EUR', 'created_at' => $started, 'updated_at' => $started,
        ]);
    }

    private function successEvent(Payment $payment, string $eventId, string $intentId): array
    {
        // Match the local order and payment references and use a timestamp inside the reservation //
        return [
            'id' => $eventId, 'type' => 'payment_intent.succeeded', 'object' => 'event', 'livemode' => false,
            'created' => $payment->created_at->copy()->addSeconds(1)->timestamp,
            'data' => ['object' => [
                'id' => $intentId, 'object' => 'payment_intent', 'status' => 'succeeded', 'capture_method' => 'automatic',
                'amount_received' => $payment->amount_minor, 'currency' => 'eur',
                'metadata' => ['payment_ref' => $payment->request_key, 'order_id' => (string) $payment->order_id],
            ]],
        ];
    }
}
