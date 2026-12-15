<?php

namespace App\Services;

use App\Models\Payout;

class StripeTransferGateway
{
    public function __construct(private StripeConnectGateway $connect) {}

    public function create(Payout $payout): array
    {
        // Send the stored destination, amount, and request reference for this payout //
        return $this->connect->client()->transfers->create([
            'amount' => $payout->amount_minor,
            'currency' => strtolower($payout->currency),
            'destination' => $payout->provider_account_id,
            'metadata' => ['transfer_ref' => $payout->request_key],
        ], ['idempotency_key' => 'seller-transfer:'.$payout->request_key])->toArray();
    }
}
