<?php

namespace Tests\Feature;

use App\Jobs\ProcessStripeWebhook;
use App\Jobs\SubmitStripeTransfer;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\Seller;
use App\Models\User;
use App\Services\StripeConnectGateway;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\CaseInsensitiveArray;
use Tests\Fixtures\SellerTransferRecords;
use Tests\TestCase;

class StripeSellerTransferTest extends TestCase
{
    use LazilyRefreshDatabase, SellerTransferRecords;

    private const SIGNING_SECRET = 'whsec_transfer_fixture';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.webhook_secret' => self::SIGNING_SECRET]);
        Queue::fake([SubmitStripeTransfer::class, ProcessStripeWebhook::class]);
    }

    public function test_each_transfer_uses_its_own_connect_account_and_seller_balance(): void
    {
        // Create separately funded sellers to verify both provider destination and local debit //
        $owner = User::factory()->create();
        $anotherOwner = User::factory()->create();
        $first = $this->connectedSeller($owner, 'first');
        $second = $this->connectedSeller($anotherOwner, 'second');

        $this->actingAs($owner, 'web');
        $this->getJson("/api/sellers/{$first->id}/balance")->assertOk()
            ->assertJsonPath('data.balances.0.available_minor', 1000);
        $this->getJson("/api/sellers/{$second->id}/balance")->assertNotFound();
        $this->postJson($this->url($second), ['amount_minor' => 700, 'currency' => 'EUR'])->assertNotFound();
        $one = $this->requestTransfer($first);
        $this->getJson("/api/sellers/{$first->id}/balance")->assertOk()->assertJsonPath('data.balances.0.available_minor', 300);

        Auth::forgetGuards();
        $this->actingAs($anotherOwner, 'web');
        $two = $this->requestTransfer($second);
        $this->getJson($this->url($second).'/'.$one->id)->assertNotFound();

        $http = Mockery::mock(ClientInterface::class);
        foreach ([$one, $two] as $payout) {
            $http->shouldReceive('request')->once()->withArgs(function ($method, $url, $headers, $params) use ($payout) {
                return $method === 'post' && $url === 'https://api.stripe.com/v1/transfers'
                    && in_array('Idempotency-Key: seller-transfer:'.$payout->request_key, $headers, true)
                    && $params === [
                        'amount' => 700, 'currency' => 'eur', 'destination' => $payout->provider_account_id,
                        'metadata' => ['transfer_ref' => $payout->request_key],
                    ];
            })->andReturn($this->response($this->receipt($payout)));
        }

        $this->usingStripe($http, function () use ($one, $two) {
            foreach ([$one, $two, $one] as $payout) {
                $this->submit($payout);
            }
        });

        foreach ([$one, $two] as $payout) {
            $this->assertDatabaseHas('payouts', [
                'id' => $payout->id,
                'status' => 'sent',
                'provider_account_id' => $payout->provider_account_id,
                'provider_payout_id' => 'tr_fixture_'.$payout->id,
            ]);
        }

        $this->getJson($this->url($second))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.stripe_transfer_id', 'tr_fixture_'.$two->id);
        $this->getJson($this->url($second).'/'.$two->id)->assertOk()
            ->assertJsonPath('data.status', 'sent')->assertJsonMissingPath('data.provider_account_id');
    }

    #[TestWith([true])]
    #[TestWith([1.5])]
    public function test_a_non_integer_transfer_amount_does_not_debit_the_seller(bool|float $amount): void
    {
        // Use a funded, connected seller so an invalid amount is the only reason to reject the request //
        $owner = User::factory()->create();
        $seller = $this->connectedSeller($owner, 'invalid-transfer-amount');
        $this->partialMock(StripeConnectGateway::class)->shouldReceive('accountStatus')->with($seller->provider_account_id)
            ->andReturn(['account_id' => $seller->provider_account_id, 'transfers_enabled' => true]);

        $this->actingAs($owner, 'web')->postJson($this->url($seller), ['amount_minor' => $amount, 'currency' => 'EUR'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_minor']);

        $this->assertDatabaseCount('payouts', 0);
        $this->getJson("/api/sellers/{$seller->id}/balance")->assertOk()
            ->assertJsonPath('data.balances.0.available_minor', 1000);
        Queue::assertNotPushed(SubmitStripeTransfer::class);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_confirmed_terminal_failure_restores_the_balance_once(bool $lostResponse): void
    {
        // Simulate a definite provider rejection and replay settlement //
        $owner = User::factory()->create();
        $seller = $this->connectedSeller($owner, 'failed');
        $this->actingAs($owner, 'web');
        $payout = $this->requestTransfer($seller);

        $http = Mockery::mock(ClientInterface::class);
        $matchesRequest = fn ($method, $url, $headers) => $method === 'post'
            && $url === 'https://api.stripe.com/v1/transfers'
            && in_array('Idempotency-Key: seller-transfer:'.$payout->request_key, $headers, true);
        $failure = $this->response([
            'error' => ['type' => 'invalid_request_error', 'code' => 'balance_insufficient', 'message' => 'Insufficient funds'],
        ], 400);

        if ($lostResponse) {
            $http->shouldReceive('request')->once()->withArgs($matchesRequest)->ordered()
                ->andThrow(ApiConnectionException::class, 'Unknown result');
            $failure[2] = new CaseInsensitiveArray(['Idempotent-Replayed' => 'true']);
        }

        $http->shouldReceive('request')->once()->withArgs($matchesRequest)->ordered()->andReturn($failure);
        $this->usingStripe($http, function () use ($payout, $lostResponse) {
            if ($lostResponse) {
                try {
                    $this->submit($payout);
                    $this->fail('The provider outcome should remain unknown.');
                } catch (ApiConnectionException) {
                    $this->assertSame(Payout::PENDING, $payout->fresh()->status);
                    $this->assertDatabaseMissing('seller_ledger_entries', ['payout_id' => $payout->id, 'kind' => 'transfer_restore']);
                }
            }

            $this->submit($payout);
            $this->submit($payout);
        });

        $this->assertSame(Payout::FAILED, $payout->fresh()->status);
        $this->assertRestored($seller, $payout);
    }

    public function test_a_signed_full_reversal_restores_once_even_before_the_creation_receipt_arrives(): void
    {
        // Deliver a reversal before the creation webhook to check event ordering //
        $owner = User::factory()->create();
        $seller = $this->connectedSeller($owner, 'reversed');
        $this->actingAs($owner, 'web');
        $payout = $this->requestTransfer($seller);

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->andThrow(ApiConnectionException::class, 'Unknown result');
        $this->usingStripe($http, function () use ($payout) {
            try {
                $this->submit($payout);
                $this->fail('The provider outcome should remain unknown.');
            } catch (ApiConnectionException) {
                $this->assertSame(Payout::PENDING, $payout->fresh()->status);
            }
        });

        $this->travel(23)->hours();
        $this->getJson($this->url($seller).'/'.$payout->id)->assertOk()->assertJsonPath('data.requires_reconciliation', true);
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldNotReceive('request');
        $this->usingStripe($http, fn () => $this->submit($payout));

        $receipt = $this->receipt($payout);
        $full = [...$receipt, 'reversed' => true, 'amount_reversed' => 700];
        $this->event('evt_wrong_destination', 'transfer.reversed', [...$full, 'destination' => 'acct_someone_else']);
        $this->assertSame(Payout::PENDING, $payout->fresh()->status);
        $this->event('evt_partial', 'transfer.reversed', [...$receipt, 'amount_reversed' => 350]);
        $this->getJson("/api/sellers/{$seller->id}/balance")->assertOk()->assertJsonPath('data.balances.0.available_minor', 300);

        $this->event('evt_reversal', 'transfer.reversed', $full);
        $this->event('evt_reversal', 'transfer.reversed', $full);
        $this->event('evt_reversal_again', 'transfer.reversed', $full);
        $this->event('evt_late_created', 'transfer.created', $receipt);

        $this->assertSame(Payout::REVERSED, $payout->fresh()->status);
        $this->assertSame($receipt['id'], $payout->fresh()->provider_payout_id);
        $this->assertRestored($seller, $payout);
        $this->assertDatabaseHas('payment_events', ['provider_event_id' => 'evt_reversal_again', 'payout_id' => $payout->id, 'status' => 'processed']);
    }

    public function test_a_dispute_hold_blocks_requests_and_defers_unsubmitted_transfers(): void
    {
        // Add a hold before evaluating new requests and pending payout jobs //
        $owner = User::factory()->create();
        $seller = $this->connectedSeller($owner, 'held');
        $this->actingAs($owner, 'web');
        $payout = $this->requestTransfer($seller);
        $offer = $this->createOffer($this->createProduct('held-product'), $seller->id);
        $history = $this->createOrderHistory($offer, $seller->id, User::factory()->create());
        $payment = Payment::forceCreate([
            'order_id' => $history['order'], 'provider' => Payment::STRIPE, 'provider_payment_id' => 'pi_held',
            'request_key' => fake()->uuid(), 'status' => 'paid', 'amount_minor' => 1000, 'currency' => 'EUR',
        ]);
        $dispute = PaymentDispute::create([
            'payment_id' => $payment->id, 'provider_dispute_id' => 'du_held', 'stripe_intent_id' => 'pi_held',
            'status' => 'open', 'provider_status' => 'needs_response', 'amount_minor' => 100,
            'currency' => 'EUR', 'fee_minor' => 0, 'opened_at' => now(), 'needs_reconciliation' => true,
        ]);
        $hold = $dispute->holds()->create(['seller_id' => $seller->id]);

        $this->postJson($this->url($seller), ['amount_minor' => 100, 'currency' => 'EUR'])->assertConflict();
        $this->getJson("/api/sellers/{$seller->id}/balance")->assertOk()->assertJsonPath('data.transfers_paused', true);

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldNotReceive('request');
        $this->usingStripe($http, fn () => $this->submit($payout));
        $this->assertNull($payout->fresh()->submission_started_at);

        $this->artisan('transfers:submit-pending')->assertSuccessful();
        Queue::assertPushed(SubmitStripeTransfer::class, 1);
        $hold->update(['released_at' => now()]);
        $this->artisan('transfers:submit-pending')->assertSuccessful();
        Queue::assertPushed(SubmitStripeTransfer::class, 2);
    }

    private function requestTransfer(Seller $seller): Payout
    {
        $this->partialMock(StripeConnectGateway::class)->shouldReceive('accountStatus')->once()->with($seller->provider_account_id)
            ->andReturn(['account_id' => $seller->provider_account_id, 'transfers_enabled' => true]);
        $id = $this->postJson($this->url($seller), ['amount_minor' => 700, 'currency' => 'eur'])
            ->assertAccepted()->assertJsonPath('data.status', 'pending')->json('data.id');
        Queue::assertPushed(SubmitStripeTransfer::class, fn ($job) => $job->payoutId === $id);

        return Payout::findOrFail($id);
    }

    private function assertRestored(Seller $seller, Payout $payout): void
    {
        $this->getJson("/api/sellers/{$seller->id}/balance")->assertOk()->assertJsonPath('data.balances.0.available_minor', 1000);
        $entries = DB::table('seller_ledger_entries')->where('payout_id', $payout->id)->orderBy('id')->pluck('amount_minor');
        $this->assertSame([-700, 700], $entries->all());
    }

    private function url(Seller $seller): string
    {
        return "/api/sellers/{$seller->id}/transfers";
    }

    private function submit(Payout $payout): void
    {
        app()->call([new SubmitStripeTransfer($payout->id), 'handle']);
    }

    private function receipt(Payout $payout): array
    {
        // Build a receipt using the original payout destination, currency, amount, and reference //
        return [
            'id' => 'tr_fixture_'.$payout->id, 'object' => 'transfer', 'livemode' => false,
            'amount' => $payout->amount_minor, 'currency' => 'eur', 'destination' => $payout->provider_account_id,
            'metadata' => ['transfer_ref' => $payout->request_key], 'amount_reversed' => 0, 'reversed' => false,
        ];
    }

    private function response(array $body, int $status = 200): array
    {
        return [json_encode($body, JSON_THROW_ON_ERROR), $status, []];
    }

    private function usingStripe(ClientInterface $http, callable $callback): void
    {
        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            $callback();
        } finally {
            ApiRequestor::setHttpClient($original);
        }
    }

    private function event(string $id, string $type, array $receipt): void
    {
        $body = json_encode([
            'id' => $id, 'type' => $type, 'object' => 'event', 'livemode' => false,
            'created' => now()->timestamp, 'data' => ['object' => $receipt],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, self::SIGNING_SECRET);
        $this->call('POST', '/api/webhooks/stripe', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], content: $body)->assertNoContent();

        $event = PaymentEvent::where('provider_event_id', $id)->sole();
        app()->call([new ProcessStripeWebhook($event->id), 'handle']);
    }
}
