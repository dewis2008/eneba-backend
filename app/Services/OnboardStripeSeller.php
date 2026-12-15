<?php

namespace App\Services;

use App\Models\Seller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;

class OnboardStripeSeller
{
    public function __construct(private StripeConnectGateway $stripe) {}

    public function status(Seller $seller): array
    {
        // Return the pre-onboarding state when the seller has no connected Stripe account //
        if ($seller->payout_provider !== 'stripe' || $seller->provider_account_id === null) {
            return [
                'account_id' => null,
                'details_submitted' => false,
                'transfers_enabled' => false,
                'payouts_enabled' => false,
            ];
        }

        try {
            return $this->stripe->accountStatus($seller->provider_account_id);
        } catch (ApiErrorException) {
            abort(502, 'Stripe account status is unavailable.');
        }
    }

    public function link(Seller $seller): array
    {
        $this->stripe->client();
        // Persist a reusable account creation key before calling Stripe //
        $seller = DB::transaction(function () use ($seller) {
            $locked = Seller::lockForUpdate()->findOrFail($seller->id);
            abort_if($locked->payout_provider !== null && $locked->payout_provider !== 'stripe', 409, 'Seller already has a payout provider.');

            if ($locked->provider_account_id === null) {
                if ($locked->connect_request_key === null) {
                    $locked->forceFill(['connect_request_key' => (string) Str::uuid(), 'connect_started_at' => now()])->save();
                }
                abort_if($locked->connect_started_at->lte(now()->subHours(23)), 409, 'The Stripe account setup requires reconciliation.');
            }

            return $locked;
        });

        try {
            // Reuse the account across refresh links and idempotent creation retries //
            $accountId = $seller->provider_account_id ?? $this->stripe->createAccount($seller->connect_request_key);
            DB::transaction(function () use ($seller, $accountId) {
                $locked = Seller::lockForUpdate()->findOrFail($seller->id);
                abort_unless($locked->provider_account_id === null || $locked->provider_account_id === $accountId, 409);

                if ($locked->provider_account_id === null) {
                    $locked->forceFill(['payout_provider' => 'stripe', 'provider_account_id' => $accountId])->save();
                }
            });

            return $this->stripe->onboardingLink($accountId, $seller->id);
        } catch (ApiErrorException) {
            abort(502, 'Stripe onboarding is unavailable.');
        }
    }
}
