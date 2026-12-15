<?php

namespace Tests\Feature;

use App\Jobs\ReconcileStripeDispute;
use App\Jobs\SubmitStripeRefund;
use App\Models\OrderItem;
use App\Models\PaymentDispute;
use App\Models\Refund;
use App\Models\Seller;
use App\Models\User;
use App\Services\StripeDisputeGateway;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Fixtures\RefundRecords;
use Tests\TestCase;

class StripeDisputeTest extends TestCase
{
    use LazilyRefreshDatabase, RefundRecords;

    private const SIGNING_SECRET = 'whsec_dispute_fixture';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fixture', 'services.stripe.webhook_secret' => self::SIGNING_SECRET]);
        Queue::fake([SubmitStripeRefund::class, ReconcileStripeDispute::class]);
    }

    public function test_open_dispute_debits_only_proceeds_remaining_after_a_successful_refund(): void
    {
        // Apply a refund first so the dispute can only debit the remaining seller earnings //
        $this->freezeTime();
        $order = $this->orderWithSales();
        $refund = $this->requestRefund($order);
        $this->webhook('evt_refunded', 'refund.updated', $this->refundSnapshot($refund, 'succeeded'))->assertNoContent();

        $snapshot = $this->disputeSnapshot(fee: 150);
        $this->webhook('evt_open', 'charge.dispute.created', $snapshot)->assertNoContent();
        $this->webhook('evt_open', 'charge.dispute.created', $snapshot)->assertNoContent();
        $this->webhook('evt_open_again', 'charge.dispute.updated', $snapshot)->assertNoContent();

        $this->assertDatabaseHas('payment_disputes', [
            'status' => 'open', 'provider_status' => 'needs_response', 'amount_minor' => 1000,
            'currency' => 'EUR', 'fee_minor' => 150, 'fee_currency' => 'USD',
            'resolved_at' => null, 'needs_reconciliation' => false,
        ]);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'refund', 'amount_minor' => -360]);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'dispute', 'amount_minor' => -540]);
        $this->assertSame(0, $this->balance($order['seller_order']));
        $this->assertDatabaseCount('seller_ledger_entries', 3);
    }

    #[TestWith(['won', 900, 1])]
    #[TestWith(['lost', 450, 0])]
    public function test_dispute_outcomes_and_replayed_closures_only_reverse_a_win(string $outcome, int $balance, int $reversals): void
    {
        // Exercise the distinct provider outcomes and verify replay does not duplicate a credit //
        $this->freezeTime();
        $order = $this->orderWithSales();
        $opened = now()->timestamp;
        $open = $this->disputeSnapshot(amount: 500, opened: $opened);
        $this->webhook('evt_open', 'charge.dispute.created', $open)->assertNoContent();
        $this->travel(1)->minute();

        $closed = $this->disputeSnapshot(status: $outcome, amount: 500, opened: $opened);
        $this->webhook('evt_close', 'charge.dispute.closed', $closed)->assertNoContent();
        $this->webhook('evt_close_again', 'charge.dispute.closed', $closed)->assertNoContent();
        $this->webhook('evt_open_delayed', 'charge.dispute.updated', $open, $opened)->assertNoContent();

        $this->assertDatabaseHas('payment_disputes', [
            'status' => $outcome, 'opened_at' => date('Y-m-d H:i:s', $opened), 'resolved_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'dispute', 'amount_minor' => -450]);
        $this->assertSame($reversals, DB::table('seller_ledger_entries')->where('kind', 'dispute_reversal')->count());
        $this->assertSame($balance, $this->balance($order['seller_order']));
    }

    public function test_two_seller_dispute_is_prorated_and_the_next_dispute_cannot_overdraw_either_sale(): void
    {
        // Use a multi-seller order to check proportional allocation and each seller's cap //
        $order = $this->orderWithSales(twoSellers: true);
        $this->webhook('evt_first', 'charge.dispute.created', $this->disputeSnapshot(amount: 1500))->assertNoContent();

        $this->assertDatabaseHas('seller_ledger_entries', ['seller_order_id' => $order['seller_order'], 'kind' => 'dispute', 'amount_minor' => -450]);
        $this->assertDatabaseHas('seller_ledger_entries', ['seller_order_id' => $order['second_group'], 'kind' => 'dispute', 'amount_minor' => -900]);
        $this->webhook('evt_second', 'charge.dispute.created', $this->disputeSnapshot(id: 'du_second', amount: 3000))->assertNoContent();
        $this->assertSame(0, $this->balance($order['seller_order']));
        $this->assertSame(0, $this->balance($order['second_group']));
    }

    public function test_pending_refund_holds_only_its_seller_until_both_stripe_objects_are_reconciled(): void
    {
        // Leave one seller's refund pending to check the hold scope and later release //
        $this->freezeTime();
        $order = $this->orderWithSales(twoSellers: true);
        $refund = $this->requestRefund($order);
        $refund->update(['submission_started_at' => now()]);
        $opened = now()->timestamp;
        $this->webhook('evt_overlap', 'charge.dispute.created', $this->disputeSnapshot(amount: 3000, opened: $opened))->assertNoContent();
        $dispute = PaymentDispute::sole();

        Queue::assertPushed(ReconcileStripeDispute::class, fn ($job) => $job->disputeId === $dispute->id);
        $this->assertTrue($dispute->needs_reconciliation);
        $this->assertTrue(Seller::findOrFail($order['seller'])->transfersPaused());
        $this->assertFalse(Seller::transfersAllowed()->whereKey($order['seller'])->exists());
        $this->getJson("/api/sellers/{$order['seller']}")->assertOk()->assertJsonPath('transfers_paused', true);
        $this->assertTrue(Seller::transfersAllowed()->whereKey($order['second_seller'])->exists());
        $this->assertDatabaseCount('seller_ledger_entries', 2);
        $this->postJson("/api/admin/orders/{$order['order']}/refunds", [
            'items' => [['order_item_id' => $order['item'], 'amount_minor' => 1]],
        ], ['Idempotency-Key' => 'after-dispute'])->assertConflict();

        $this->webhook('evt_refund_succeeded', 'refund.updated', $this->refundSnapshot($refund, 'succeeded'))->assertNoContent();
        $this->assertDatabaseHas('refunds', ['id' => $refund->id, 'status' => 'succeeded']);
        $this->assertDatabaseCount('seller_ledger_entries', 2);

        $this->travel(1)->minute();
        $http = $this->mock(ClientInterface::class);
        $http->shouldReceive('request')->twice()->withArgs(
            fn ($method, $url) => $method === 'get' && $url === 'https://api.stripe.com/v1/disputes/du_fixture',
        )->andReturn($this->stripeResponse($this->disputeSnapshot(status: 'lost', amount: 3000, opened: $opened)));
        $http->shouldReceive('request')->twice()->withArgs(
            fn ($method, $url, $headers, $params) => $method === 'get' && $url === 'https://api.stripe.com/v1/refunds'
                && ($params['payment_intent'] ?? null) === 'pi_refunds',
        )->andReturn(
            $this->stripeResponse($this->stripeList($this->refundSnapshot($refund, 'pending'))),
            $this->stripeResponse($this->stripeList($this->refundSnapshot($refund, 'succeeded'))),
        );

        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            $job = new ReconcileStripeDispute($dispute->id);
            app()->call([$job, 'handle']);
            $this->assertTrue($dispute->fresh()->needs_reconciliation);
            $this->assertDatabaseCount('seller_ledger_entries', 2);

            app()->call([$job, 'handle']);
            app()->call([$job, 'handle']);
        } finally {
            ApiRequestor::setHttpClient($original);
        }

        $this->assertDatabaseHas('payment_disputes', ['id' => $dispute->id, 'status' => 'lost', 'needs_reconciliation' => false]);
        $this->assertTrue(Seller::transfersAllowed()->whereKey($order['seller'])->exists());
        $this->getJson("/api/sellers/{$order['seller']}")->assertOk()->assertJsonPath('transfers_paused', false);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'refund', 'amount_minor' => -360]);
        $this->assertDatabaseHas('seller_ledger_entries', ['seller_order_id' => $order['seller_order'], 'kind' => 'dispute', 'amount_minor' => -540]);
        $this->assertDatabaseHas('seller_ledger_entries', ['seller_order_id' => $order['second_group'], 'kind' => 'dispute', 'amount_minor' => -1800]);
        $this->assertDatabaseCount('seller_ledger_entries', 5);
    }

    public function test_an_unsubmitted_refund_is_canceled_only_after_checking_stripe(): void
    {
        // Leave the refund queued while Stripe reports on whether it exists //
        $this->freezeTime();
        $order = $this->orderWithSales();
        $refund = $this->requestRefund($order);
        $snapshot = $this->disputeSnapshot();
        $this->webhook('evt_overlap', 'charge.dispute.created', $snapshot)->assertNoContent();

        $dispute = PaymentDispute::sole();
        $this->assertTrue($dispute->needs_reconciliation);
        $this->assertDatabaseHas('refunds', ['id' => $refund->id, 'status' => 'pending', 'submission_started_at' => null]);
        $this->assertDatabaseCount('seller_ledger_entries', 1);

        $stripe = $this->mock(StripeDisputeGateway::class);
        $stripe->shouldReceive('dispute')->once()->with($dispute->provider_dispute_id)->andReturn($snapshot);
        $stripe->shouldReceive('refunds')->once()->andReturn([]);
        $job = new ReconcileStripeDispute($dispute->id);
        app()->call([$job, 'handle']);

        $this->assertDatabaseHas('refunds', ['id' => $refund->id, 'status' => 'canceled']);
        $this->assertDatabaseMissing('seller_ledger_entries', ['kind' => 'refund']);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'dispute', 'amount_minor' => -900]);
        $this->assertTrue(Seller::transfersAllowed()->whereKey($order['seller'])->exists());
    }

    private function orderWithSales(bool $twoSellers = false): array
    {
        $order = $this->refundableOrder();
        $first = OrderItem::findOrFail($order['item']);
        $order['seller'] = $first->seller_id;
        $this->sale($first->seller_id, $first->seller_order_id, 900);

        if ($twoSellers) {
            $seller = $this->createSeller('second-shop');
            $group = $order['payment']->order->sellerOrders()->create(['seller_id' => $seller, 'seller_name' => 'Other Shop']);
            $offer = $this->createOffer($this->createProduct('second-game'), $seller);
            $group->items()->create([
                ...$first->only(['order_id', 'product_name', 'platform', 'region', 'edition', 'quantity', 'discount_minor', 'tax_minor', 'buyer_fee_minor']),
                'offer_id' => $offer, 'seller_id' => $seller, 'unit_price_minor' => 2000,
                'commission_minor' => 200, 'seller_proceeds_minor' => 1800,
            ]);
            $order['payment']->order->update(['total_minor' => 3000]);
            $order['payment']->update(['amount_minor' => 3000]);
            $this->sale($seller, $group->id, 1800);
            $order['second_seller'] = $seller;
            $order['second_group'] = $group->id;
        }

        return $order;
    }

    private function sale(int $seller, int $group, int $amount): void
    {
        DB::table('seller_ledger_entries')->insert([
            'seller_id' => $seller, 'seller_order_id' => $group, 'kind' => 'sale', 'source_key' => 'sale:seller_order:'.$group,
            'amount_minor' => $amount, 'currency' => 'EUR', 'available_at' => now(), 'created_at' => now(),
        ]);
    }

    private function balance(int $group): int
    {
        return (int) DB::table('seller_ledger_entries')->where('seller_order_id', $group)->sum('amount_minor');
    }

    private function requestRefund(array $order): Refund
    {
        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $id = $this->postJson("/api/admin/orders/{$order['order']}/refunds", [
            'items' => [['order_item_id' => $order['item'], 'amount_minor' => 400]],
        ], ['Idempotency-Key' => 'refund-dispute-fixture'])->assertAccepted()->json('data.id');

        return Refund::findOrFail($id);
    }

    private function disputeSnapshot(string $status = 'needs_response', int $amount = 1000, string $id = 'du_fixture', int $fee = 0, ?int $opened = null): array
    {
        return [
            'id' => $id, 'object' => 'dispute', 'status' => $status, 'amount' => $amount, 'currency' => 'eur',
            'payment_intent' => 'pi_refunds', 'charge' => 'ch_fixture', 'created' => $opened ?? now()->timestamp,
            'balance_transactions' => $fee === 0 ? [] : [['id' => 'txn_fee', 'amount' => -$amount, 'fee' => $fee, 'currency' => 'usd']],
        ];
    }

    private function refundSnapshot(Refund $refund, string $status): array
    {
        return [
            'id' => 're_overlap', 'object' => 'refund', 'status' => $status, 'amount' => $refund->amount_minor,
            'currency' => 'eur', 'payment_intent' => 'pi_refunds', 'metadata' => ['refund_ref' => $refund->request_key],
        ];
    }

    private function stripeResponse(array $object): array
    {
        return [json_encode($object, JSON_THROW_ON_ERROR), 200, []];
    }

    private function stripeList(array $refund): array
    {
        return ['object' => 'list', 'data' => [$refund], 'has_more' => false, 'url' => '/v1/refunds'];
    }

    private function webhook(string $event, string $type, array $object, ?int $created = null): TestResponse
    {
        $body = json_encode([
            'id' => $event, 'object' => 'event', 'type' => $type, 'livemode' => false,
            'created' => $created ?? now()->timestamp, 'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
        $time = time();

        return $this->call('POST', '/api/webhooks/stripe', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$time.',v1='.hash_hmac('sha256', $time.'.'.$body, self::SIGNING_SECRET),
        ], content: $body);
    }
}
