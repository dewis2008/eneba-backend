<?php

namespace App\Services;

use Illuminate\Support\Facades\Config;
use Stripe\StripeClient;

class StripeConnectGateway
{
    public function client(): StripeClient
    {
        // Limit Connect account and transfer calls to a configured Stripe test platform //
        $key = config('services.stripe.secret');
        abort_unless(is_string($key) && preg_match('/\A(?:sk|rk)_test_/', $key), 503, 'Stripe Connect test mode is unavailable.');

        return new StripeClient($key);
    }

    public function createAccount(string $requestKey): string
    {
        // Reuse the same provider key if onboarding retries account creation //
        $account = $this->client()->accounts->create([
            'type' => 'express',
            'capabilities' => ['transfers' => ['requested' => true]],
        ], ['idempotency_key' => 'seller-connect:'.$requestKey]);

        abort_unless(is_string($account->id) && str_starts_with($account->id, 'acct_'), 502, 'Unexpected Stripe account.');

        return $account->id;
    }

    public function accountStatus(string $accountId): array
    {
        $account = $this->client()->accounts->retrieve($accountId);
        abort_unless($account->id === $accountId, 502, 'Unexpected Stripe account.');

        return [
            'account_id' => $accountId,
            'details_submitted' => $account->details_submitted === true,
            'transfers_enabled' => $account->capabilities?->transfers === 'active',
            'payouts_enabled' => $account->payouts_enabled === true,
        ];
    }

    public function onboardingLink(string $accountId, int $sellerId): array
    {
        // Return the seller to the frontend for completion or a fresh onboarding link //
        $settingsUrl = rtrim(Config::string('app.frontend_url'), '/')."/seller/{$sellerId}/connect";
        $link = $this->client()->accountLinks->create([
            'account' => $accountId,
            'type' => 'account_onboarding',
            'return_url' => $settingsUrl.'?onboarding=return',
            'refresh_url' => $settingsUrl.'?onboarding=refresh',
        ]);

        return ['account_id' => $accountId, 'url' => $link->url, 'expires_at' => $link->expires_at];
    }
}
