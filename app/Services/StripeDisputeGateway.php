<?php

namespace App\Services;

use App\Models\PaymentDispute;
use Illuminate\Support\Facades\Config;
use Stripe\StripeClient;

class StripeDisputeGateway
{
    public function dispute(string $disputeId): array
    {
        return $this->client()->disputes->retrieve($disputeId)->toArray();
    }

    public function refunds(PaymentDispute $dispute): array
    {
        // Index the Stripe refunds for this payment by their local request references //
        $refunds = [];

        foreach ($this->client()->refunds->all([
            'payment_intent' => $dispute->stripe_intent_id,
            'limit' => 100,
        ])->autoPagingIterator() as $refund) {
            $ref = $refund->metadata?->refund_ref;

            if (is_string($ref)) {
                $refunds[$ref] = $refund->toArray();
            }
        }

        return $refunds;
    }

    private function client(): StripeClient
    {
        return new StripeClient(Config::string('services.stripe.secret'));
    }
}
