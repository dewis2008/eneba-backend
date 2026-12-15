<?php

namespace App\Services;

use App\Models\Refund;
use Illuminate\Support\Facades\Config;
use Stripe\StripeClient;

class StripeRefundGateway
{
    public function create(Refund $refund): array
    {
        // Target the recorded capture when refunding a payment that did not fulfill the order //
        $stripe = new StripeClient(Config::string('services.stripe.secret'));

        return $stripe->refunds->create([
            'payment_intent' => $refund->stripeIntentId(),
            'amount' => (int) $refund->amount_minor,
            'metadata' => ['refund_ref' => $refund->request_key],
        ], ['idempotency_key' => 'refund:'.$refund->request_key])->toArray();
    }
}
