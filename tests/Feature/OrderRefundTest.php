<?php

namespace Tests\Feature;

use App\Jobs\SubmitStripeRefund;
use App\Models\Refund;
use App\Models\User;
use App\Services\ApplyStripeRefund;
use App\Services\StripeRefundGateway;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Fixtures\RefundRecords;
use Tests\TestCase;

class OrderRefundTest extends TestCase
{
    use LazilyRefreshDatabase, RefundRecords;

    private const SIGNING_SECRET = 'whsec_refund_fixture';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.webhook_secret' => self::SIGNING_SECRET]);
        Queue::fake([SubmitStripeRefund::class]);
    }

    public function test_admin_refunds_by_line_and_stripe_replays_preserve_ledger_and_keys(): void
    {
        // Create a settled sale so an administrator can allocate a partial refund against a real line //
        $order = $this->refundableOrder();
        $url = "/api/admin/orders/{$order['order']}/refunds";
        $this->actingAs(User::factory()->create(), 'web')->postJson($url)->assertNotFound();

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $partial = ['items' => [['order_item_id' => $order['item'], 'amount_minor' => 333]]];

        $this->postJson($url, $partial)->assertUnprocessable();
        $id = $this->postJson($url, $partial, ['Idempotency-Key' => 'partial'])
            ->assertAccepted()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.items.0.seller_debit_minor', 299)->json('data.id');
        $this->postJson($url, $partial, ['Idempotency-Key' => 'partial'])->assertAccepted()->assertJsonPath('data.id', $id);
        $this->postJson($url, ['items' => [['order_item_id' => $order['item']]]], ['Idempotency-Key' => 'partial'])->assertConflict();
        $refund = Refund::findOrFail($id);
        $this->submitToStripe($refund);

        $this->postJson($url, ['items' => [['order_item_id' => $order['item'], 'amount_minor' => 668]]], ['Idempotency-Key' => 'too-much'])
            ->assertConflict();
        $restId = $this->postJson($url, ['items' => [['order_item_id' => $order['item']]]], ['Idempotency-Key' => 'rest'])
            ->assertAccepted()->assertJsonPath('data.amount_minor', 667)->assertJsonPath('data.items.0.seller_debit_minor', 601)->json('data.id');
        $this->assertDatabaseCount('seller_ledger_entries', 0);

        $this->refundWebhook($refund, 'evt_succeeded', 'succeeded')->assertNoContent();
        $this->refundWebhook($refund, 'evt_succeeded', 'succeeded')->assertNoContent();
        $this->refundWebhook($refund, 'evt_succeeded_again', 'succeeded')->assertNoContent();
        $this->refundWebhook($refund, 'evt_pending_late', 'pending')->assertNoContent();
        $this->refundWebhook(Refund::findOrFail($restId), 'evt_rest', 'succeeded')->assertNoContent();

        $this->getJson("{$url}/{$id}")->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->assertDatabaseCount('seller_ledger_entries', 2);
        $this->assertSame(-900, (int) DB::table('seller_ledger_entries')->sum('amount_minor'));
        $this->assertSame(100, (int) DB::table('refund_items')->sum('commission_reversal_minor'));
        $this->assertDatabaseHas('product_keys', ['id' => $order['key'], 'order_item_id' => $order['item'], 'status' => 'sold']);
    }

    public function test_a_returned_refund_restores_capacity_and_compensates_the_ledger_once(): void
    {
        // Start from a successful refund and replay the later Stripe failure //
        $order = $this->refundableOrder();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $url = "/api/admin/orders/{$order['order']}/refunds";
        $body = ['items' => [['order_item_id' => $order['item']]]];

        $id = $this->postJson($url, $body, ['Idempotency-Key' => 'first'])->assertAccepted()->json('data.id');
        $refund = Refund::findOrFail($id);
        $this->refundWebhook($refund, 'evt_ok', 'succeeded')->assertNoContent();
        $this->refundWebhook($refund, 'evt_failed', 'failed')->assertNoContent();
        $this->refundWebhook($refund, 'evt_failed_replay', 'failed')->assertNoContent();
        $this->refundWebhook($refund, 'evt_stale_success', 'succeeded')->assertNoContent();

        $this->assertDatabaseCount('seller_ledger_entries', 2);
        $this->assertSame(0, (int) DB::table('seller_ledger_entries')->sum('amount_minor'));
        $this->assertDatabaseHas('refunds', ['id' => $id, 'status' => 'failed']);
        $this->postJson($url, $body, ['Idempotency-Key' => 'retry'])->assertAccepted()->assertJsonPath('data.amount_minor', 1000);
    }

    private function submitToStripe(Refund $refund): void
    {
        $http = $this->mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(function ($method, $url, $headers, $params) use ($refund) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/refunds', $url);
            $this->assertContains('Idempotency-Key: refund:'.$refund->request_key, $headers);
            $this->assertSame('pi_refunds', $params['payment_intent']);
            $this->assertSame(333, $params['amount']);

            return true;
        })->andReturn([json_encode($this->snapshot($refund, 'pending'), JSON_THROW_ON_ERROR), 200, []]);
        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            $job = new SubmitStripeRefund($refund->id);
            $job->handle(app(StripeRefundGateway::class), app(ApplyStripeRefund::class));
            $job->handle(app(StripeRefundGateway::class), app(ApplyStripeRefund::class));
        } finally {
            ApiRequestor::setHttpClient($original);
        }
    }

    private function snapshot(Refund $refund, string $status): array
    {
        return [
            'id' => 're_fixture_'.$refund->id, 'object' => 'refund', 'status' => $status,
            'amount' => $refund->amount_minor, 'currency' => 'eur', 'payment_intent' => 'pi_refunds',
            'metadata' => ['refund_ref' => $refund->request_key],
        ];
    }

    private function refundWebhook(Refund $refund, string $event, string $status): TestResponse
    {
        // Wrap a refund snapshot in the signed platform event consumed by the application //
        $body = json_encode([
            'id' => $event, 'object' => 'event', 'type' => $status === 'failed' ? 'refund.failed' : 'refund.updated',
            'created' => now()->timestamp, 'livemode' => false, 'data' => ['object' => $this->snapshot($refund, $status)],
        ], JSON_THROW_ON_ERROR);
        $time = time();

        return $this->call('POST', '/api/webhooks/stripe', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, self::SIGNING_SECRET),
        ], content: $body);
    }
}
