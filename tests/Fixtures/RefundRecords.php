<?php

namespace Tests\Fixtures;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Str;

trait RefundRecords
{
    use CatalogRecords;

    private function refundableOrder(): array
    {
        // Create a paid order with a sold key and a confirming Stripe payment //
        $seller = $this->createSeller('refund-shop');
        $offer = $this->createOffer($this->createProduct('refund-game'), $seller);
        $history = $this->createOrderHistory($offer, $seller, User::factory()->create());
        $key = $this->addKey($offer, ['order_item_id' => $history['item'], 'status' => 'sold']);
        $payment = Payment::forceCreate([
            'order_id' => $history['order'], 'provider' => Payment::STRIPE, 'provider_payment_id' => 'pi_refunds',
            'request_key' => (string) Str::uuid(), 'status' => 'paid', 'amount_minor' => 1000, 'currency' => 'EUR', 'paid_at' => now(),
        ]);
        $payment->order->update(['confirmed_payment_id' => $payment->id]);

        return [...$history, 'key' => $key, 'payment' => $payment];
    }
}
