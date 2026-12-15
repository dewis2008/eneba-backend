<?php

namespace Tests\Feature;

use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class StripeConnectTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_owner_can_onboard_a_test_account_and_refresh_its_link(): void
    {
        // Capture provider requests to distinguish account creation from a refreshed onboarding link //
        config(['services.stripe.secret' => 'sk_test_fixture', 'app.frontend_url' => 'http://localhost:3000']);
        $owner = User::factory()->create();
        $seller = Seller::forceCreate(['owner_user_id' => $owner->id, 'display_name' => 'Seller', 'slug' => 'seller']);
        $url = "/api/sellers/{$seller->id}/connect";
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'web')->postJson($url.'/onboarding')->assertNotFound();
        Auth::forgetGuards();
        $this->actingAs($owner, 'web')->getJson($url)->assertOk()->assertJsonPath('data.account_id', null);

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(function ($method, $url, $headers, $params) use ($seller) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/accounts', $url);
            $this->assertContains('Idempotency-Key: seller-connect:'.$seller->fresh()->connect_request_key, $headers);
            $this->assertSame('express', $params['type']);
            $this->assertSame('true', $params['capabilities']['transfers']['requested']);

            return true;
        })->andReturn(['{"object":"account","id":"acct_seller"}', 200, []]);
        $http->shouldReceive('request')->twice()->withArgs(function ($method, $url, $headers, $params) use ($seller) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/account_links', $url);
            $this->assertSame('acct_seller', $params['account']);
            $this->assertSame('account_onboarding', $params['type']);
            $this->assertSame("http://localhost:3000/seller/{$seller->id}/connect?onboarding=refresh", $params['refresh_url']);

            return true;
        })->andReturn(['{"object":"account_link","url":"https://connect.stripe.com/setup/test","expires_at":1900000000}', 200, []]);
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && $url === 'https://api.stripe.com/v1/accounts/acct_seller')
            ->andReturn(['{"object":"account","id":"acct_seller","details_submitted":true,"capabilities":{"transfers":"active"},"payouts_enabled":false}', 200, []]);

        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            $this->postJson($url.'/onboarding')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('data.url', 'https://connect.stripe.com/setup/test');
            $this->postJson($url.'/onboarding')->assertOk()->assertJsonPath('data.account_id', 'acct_seller');
            $this->getJson($url)->assertOk()->assertJsonPath('data.transfers_enabled', true)->assertJsonPath('data.payouts_enabled', false);
        } finally {
            ApiRequestor::setHttpClient($original);
        }

        $this->assertDatabaseHas('sellers', ['id' => $seller->id, 'payout_provider' => 'stripe', 'provider_account_id' => 'acct_seller']);
        config(['services.stripe.secret' => 'sk_live_fixture']);
        $this->postJson($url.'/onboarding')->assertServiceUnavailable();
    }
}
