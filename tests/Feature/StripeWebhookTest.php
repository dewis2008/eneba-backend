<?php

namespace Tests\Feature;

use App\Jobs\CreateStripeCheckoutSession;
use App\Jobs\ProcessStripeWebhook;
use App\Jobs\ReleaseExpiredReservations;
use App\Jobs\SubmitStripeRefund;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Refund;
use App\Models\User;
use App\Services\ApplyStripeRefund;
use App\Services\FulfillOrder;
use App\Services\StripeRefundGateway;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    private const SIGNING_SECRET = 'whsec_checkout_test_fixture';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.secret' => 'sk_test_fixture',
            'services.stripe.webhook_secret' => self::SIGNING_SECRET,
        ]);
    }

    public function test_a_signed_test_mode_capture_fulfills_once_and_marks_reserved_keys_sold(): void
    {
        // Reserve stock before sending a signed capture and replaying the same event //
        $this->freezeTime();
        $payment = $this->startPayment();
        Queue::fake([ProcessStripeWebhook::class]);

        $event = $this->capture($payment, 'evt_first', 'pi_test_first');
        $this->sendEvent($event)->assertNoContent();

        Queue::assertPushed(ProcessStripeWebhook::class, fn ($job) => $job->eventId === PaymentEvent::sole()->id);
        $inbox = PaymentEvent::sole();
        $this->assertSame('received', $inbox->status);
        $this->assertStringNotContainsString('pi_test_first', $inbox->getRawOriginal('payload'));
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'status' => 'pending']);

        $job = new ProcessStripeWebhook($inbox->id);
        app()->call([$job, 'handle']);
        $order = $payment->order()->firstOrFail();
        $orderUpdatedAt = $order->updated_at;
        $item = $order->items()->sole();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'status' => 'fulfilled', 'confirmed_payment_id' => $payment->id,
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $payment->id, 'status' => 'paid', 'provider_payment_id' => 'pi_test_first',
        ]);
        $this->assertDatabaseHas('product_keys', [
            'order_item_id' => $item->id, 'status' => 'sold', 'reserved_until' => null,
            'sold_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('stripe_payment_captures', [
            'stripe_intent_id' => 'pi_test_first', 'payment_id' => $payment->id, 'reconciliation_reason' => null,
        ]);

        $this->travel(1)->minute();
        $this->sendEvent($event)->assertNoContent();
        app()->call([$job, 'handle']);
        $this->assertDatabaseCount('payment_events', 1);
        Queue::assertPushed(ProcessStripeWebhook::class, 1);

        $this->sendEvent([...$event, 'id' => 'evt_redelivery_different_id'])->assertNoContent();
        $duplicateJob = new ProcessStripeWebhook(PaymentEvent::where('provider_event_id', 'evt_redelivery_different_id')->sole()->id);
        app()->call([$duplicateJob, 'handle']);
        $this->assertDatabaseCount('stripe_payment_captures', 1);
        $this->assertEquals($orderUpdatedAt, $order->fresh()->updated_at);
        $this->assertDatabaseHas('payment_events', ['id' => $inbox->id, 'status' => 'processed', 'payment_id' => $payment->id]);

        $this->getJson("/api/orders/{$order->id}/payments/{$payment->id}")->assertOk()
            ->assertJsonPath('data.status', 'paid')->assertJsonPath('data.checkout_url', null);

        $this->travel(15)->minutes();
        (new ReleaseExpiredReservations)->handle();
        $this->assertDatabaseHas('product_keys', ['order_item_id' => $item->id, 'status' => 'sold']);
    }

    public function test_invalid_stale_and_wrong_mode_signatures_or_events_are_refused(): void
    {
        // Change signature timing and event mode independently to exercise acceptance checks //
        $payment = $this->startPayment();
        $event = $this->capture($payment);
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $valid = $this->signature($body, time());

        $this->sendRaw($body, '')->assertStatus(400);
        $this->sendRaw('null', $this->signature('null', time()))->assertStatus(400);
        $this->sendRaw('{', $this->signature('{', time()))->assertStatus(400);
        $this->sendRaw($body.' ', $valid)->assertStatus(400);
        $this->sendRaw($body, $this->signature($body, time() - 301))->assertStatus(400);
        $this->sendEvent([...$event, 'livemode' => true])->assertStatus(400);

        $this->assertDatabaseCount('payment_events', 0);
        $this->assertDatabaseCount('stripe_payment_captures', 0);
    }

    #[TestWith(['amount_mismatch', ['amount_received' => 999]])]
    #[TestWith(['currency_mismatch', ['currency' => 'usd']])]
    #[TestWith(['unsupported_capture', ['capture_method' => 'manual']])]
    public function test_invalid_captures_are_recorded_without_confirming(string $reason, array $fields): void
    {
        // Vary capture details and check that mismatches are retained for review //
        $this->freezeTime();
        $payment = $this->startPayment();

        $this->sendEvent($this->capture($payment, fields: $fields))->assertNoContent();

        $this->assertDatabaseHas('stripe_payment_captures', [
            'payment_id' => $payment->id, 'reconciliation_reason' => $reason,
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $payment->order_id, 'status' => 'pending', 'confirmed_payment_id' => null,
        ]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'review']);
        $this->assertDatabaseHas('product_keys', ['status' => 'reserved']);
    }

    public function test_capture_at_the_reservation_deadline_is_recorded_as_late(): void
    {
        // Use the exact expiration timestamp to test which side owns the boundary //
        $this->freezeTime();
        $payment = $this->startPayment();

        $this->travel(15)->minutes();
        $event = $this->capture($payment, fields: ['amount_received' => 1200]);
        $this->sendEvent($event)->assertNoContent();
        $this->sendEvent($event)->assertNoContent();

        $refund = Refund::sole();
        $this->assertSame(1200, $refund->amount_minor);
        $this->assertSame('pi_test_fixture', $refund->stripeIntentId());
        Queue::assertPushed(SubmitStripeRefund::class, fn ($job) => $job->refundId === $refund->id);
        $this->assertDatabaseCount('refund_items', 0);
        $this->assertDatabaseCount('seller_ledger_entries', 0);

        $this->assertDatabaseHas('stripe_payment_captures', [
            'payment_id' => $payment->id, 'reconciliation_reason' => 'late_capture',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $payment->order_id, 'status' => 'pending', 'confirmed_payment_id' => null,
        ]);
    }

    public function test_a_timely_capture_can_fulfill_after_the_deadline_while_the_reservation_remains(): void
    {
        // Advance the delivery time without releasing keys so Stripe's capture time determines eligibility //
        $this->freezeTime();
        $payment = $this->startPayment();
        $event = $this->capture($payment);

        $this->travel(16)->minutes();
        $this->sendEvent($event)->assertNoContent();

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'status' => 'fulfilled']);
        $this->assertDatabaseHas('stripe_payment_captures', ['payment_id' => $payment->id, 'reconciliation_reason' => null]);
    }

    public function test_a_timely_capture_with_released_stock_is_recorded_for_reconciliation(): void
    {
        // Expire the reservation before receiving the timely provider event //
        $this->freezeTime();
        $payment = $this->startPayment();
        $event = $this->capture($payment);

        $this->travel(16)->minutes();
        (new ReleaseExpiredReservations)->handle();
        $this->sendEvent($event)->assertNoContent();

        $this->assertDatabaseHas('stripe_payment_captures', [
            'payment_id' => $payment->id, 'reconciliation_reason' => 'reservation_unavailable',
        ]);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'status' => 'expired']);
        $this->assertDatabaseHas('product_keys', ['status' => 'available', 'order_item_id' => null]);
    }

    public function test_missing_reservation_keys_prevent_confirmation_even_for_a_timely_capture(): void
    {
        // Remove a key assignment so a valid capture still cannot fulfill the full order //
        $this->freezeTime();
        $payment = $this->startPayment();
        DB::table('product_keys')->update(['reserved_until' => null]);

        $this->sendEvent($this->capture($payment))->assertNoContent();

        $this->assertDatabaseHas('stripe_payment_captures', [
            'payment_id' => $payment->id, 'reconciliation_reason' => 'reservation_unavailable',
        ]);
        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'status' => 'pending']);
    }

    public function test_only_the_first_eligible_payment_is_selected_and_additional_captures_are_recorded(): void
    {
        // Send successful captures for the same order and check which payment won //
        $this->freezeTime();
        $winner = $this->startPayment();
        $other = $winner->order->payments()->create([
            'provider' => Payment::STRIPE,
            'request_key' => (string) Str::uuid(),
            'status' => 'ready',
            'currency' => 'EUR',
            'amount_minor' => 1000,
        ]);

        $this->sendEvent($this->capture($winner, 'evt_winner', 'pi_test_winner'))->assertNoContent();
        $this->sendEvent($this->capture($other, 'evt_extra', 'pi_test_extra'))->assertNoContent();

        $this->assertDatabaseHas('orders', ['id' => $winner->order_id, 'status' => 'fulfilled', 'confirmed_payment_id' => $winner->id]);
        $this->assertDatabaseHas('payments', ['id' => $winner->id, 'status' => 'paid']);
        $this->assertDatabaseHas('payments', ['id' => $other->id, 'status' => 'review']);
        $this->assertDatabaseHas('stripe_payment_captures', [
            'payment_id' => $other->id, 'stripe_intent_id' => 'pi_test_extra', 'reconciliation_reason' => 'additional_capture',
        ]);
        $this->assertDatabaseCount('stripe_payment_captures', 2);
    }

    public function test_an_additional_capture_refunds_its_own_intent_without_touching_the_sale_or_winning_balance(): void
    {
        // Refund the extra PaymentIntent after the original capture has posted seller earnings //
        $this->freezeTime();
        $payment = $this->startPayment();
        $this->sendEvent($this->capture($payment, 'evt_winning_payment', 'pi_winning_payment'))->assertNoContent();
        $additional = $this->capture($payment, 'evt_unused_payment', 'pi_unused_payment');
        $this->sendEvent($additional)->assertNoContent();
        $this->sendEvent([...$additional, 'id' => 'evt_unused_again'])->assertNoContent();

        $refund = Refund::sole();
        $this->assertSame($payment->id, $refund->payment_id);
        $this->assertSame('pi_unused_payment', $refund->stripeIntentId());
        $http = $this->mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(function ($method, $url, $headers, $params) use ($refund) {
            $this->assertSame('pi_unused_payment', $params['payment_intent']);
            $this->assertSame(1000, $params['amount']);
            $this->assertContains('Idempotency-Key: refund:'.$refund->request_key, $headers);

            return true;
        })->andReturn([json_encode([
            'id' => 're_unused_payment',
            'object' => 'refund',
            'status' => 'succeeded',
            'payment_intent' => 'pi_unused_payment',
            'amount' => 1000,
            'currency' => 'eur',
            'metadata' => ['refund_ref' => $refund->request_key],
        ], JSON_THROW_ON_ERROR), 200, []]);
        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            $job = new SubmitStripeRefund($refund->id);
            $job->handle(app(StripeRefundGateway::class), app(ApplyStripeRefund::class));
            $job->handle(app(StripeRefundGateway::class), app(ApplyStripeRefund::class));
        } finally {
            ApiRequestor::setHttpClient($original);
        }

        $this->artisan('refunds:reverse-unused-captures')->assertSuccessful();
        $this->assertDatabaseHas('refunds', ['id' => $refund->id, 'status' => 'succeeded']);
        $this->assertDatabaseCount('refunds', 1);
        $this->assertDatabaseCount('refund_items', 0);
        $this->assertDatabaseCount('seller_ledger_entries', 1);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'sale', 'amount_minor' => 1000]);
        $item = $payment->order->items()->sole();
        $this->assertDatabaseHas('product_keys', ['status' => 'sold', 'order_item_id' => $item->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'status' => 'paid', 'provider_payment_id' => 'pi_winning_payment']);

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $this->postJson("/api/admin/orders/{$payment->order_id}/refunds", [
            'items' => [['order_item_id' => $item->id]],
        ], ['Idempotency-Key' => 'return-winning-capture'])
            ->assertAccepted()->assertJsonPath('data.amount_minor', 1000);
    }

    public function test_one_capture_fulfills_both_sellers_and_posts_each_sale_once(): void
    {
        // Use two seller groups in one order to verify independent ledger sales //
        $this->freezeTime();
        $secondSeller = $this->createSeller('second-shop');
        $secondOffer = $this->createOffer($this->createProduct('second-game'), $secondSeller, ['price_minor' => 1500]);
        $this->addKey($secondOffer);
        $this->addKey($secondOffer);
        $payment = $this->startPayment($secondOffer);

        DB::table('order_items')->where('offer_id', $secondOffer)->update(['seller_proceeds_minor' => 2700]);

        $this->sendEvent($this->capture($payment))->assertNoContent();

        $order = $payment->order()->with('sellerOrders.items')->firstOrFail();
        $this->assertSame('fulfilled', $order->status);
        $this->assertSame(now()->toDateTimeString(), $order->fulfilled_at->toDateTimeString());
        $this->assertCount(2, $order->sellerOrders);

        foreach ($order->sellerOrders as $group) {
            $line = $group->items->sole();
            $this->assertSame($line->quantity, DB::table('product_keys')->where([
                'order_item_id' => $line->id,
                'status' => 'sold',
                'reserved_until' => null,
            ])->count());
            $this->assertDatabaseHas('seller_ledger_entries', [
                'seller_id' => $group->seller_id,
                'seller_order_id' => $group->id,
                'kind' => 'sale',
                'source_key' => 'sale:seller_order:'.$group->id,
                'amount_minor' => $group->seller_id === $secondSeller ? 2700 : 1000,
                'currency' => 'EUR',
            ]);
        }

        $fulfilledAt = $order->fulfilled_at;
        $this->travel(1)->minute();
        app(FulfillOrder::class)->handle($order->id);
        $this->sendEvent($this->capture($payment, 'evt_replayed_intent'))->assertNoContent();

        $this->assertDatabaseCount('seller_ledger_entries', 2);
        $this->assertEquals($fulfilledAt, $order->fresh()->fulfilled_at);
    }

    public function test_confirmed_legacy_orders_with_sold_keys_can_be_fulfilled(): void
    {
        // Start from an earlier confirmed order whose sold keys are still linked to their lines //
        $this->freezeTime();
        $payment = $this->startPayment();
        $payment->update(['status' => 'paid', 'paid_at' => now()]);
        $payment->order->update(['status' => 'confirmed', 'confirmed_payment_id' => $payment->id]);
        DB::table('product_keys')->update(['status' => 'sold', 'sold_at' => now(), 'reserved_until' => null]);

        $this->artisan('orders:fulfill-confirmed')->assertSuccessful();
        $this->artisan('orders:fulfill-confirmed')->assertSuccessful();

        $this->assertDatabaseHas('orders', ['id' => $payment->order_id, 'status' => 'fulfilled']);
        $this->assertDatabaseHas('product_keys', ['status' => 'sold']);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'sale', 'amount_minor' => 1000]);
        $this->assertDatabaseCount('seller_ledger_entries', 1);
    }

    private function startPayment(?int $secondOffer = null): Payment
    {
        Queue::fake([CreateStripeCheckoutSession::class, SubmitStripeRefund::class]);
        $offer = $this->createOffer($this->createProduct('game'), $this->createSeller('shop'));
        $this->addKey($offer);
        $this->actingAs(User::factory()->create(), 'web');

        $this->postJson('/api/cart/items', ['offer_id' => $offer, 'quantity' => 1])->assertOk();

        if ($secondOffer !== null) {
            $this->postJson('/api/cart/items', ['offer_id' => $secondOffer, 'quantity' => 2])->assertOk();
        }

        $quote = $this->postJson('/api/checkout/quote')->assertOk()->json('data.quote_token');
        $order = $this->postJson('/api/orders', ['quote_token' => $quote], ['Idempotency-Key' => 'stripe-test'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/orders/{$order}/payments")->assertAccepted();

        return Payment::sole();
    }

    private function capture(Payment $payment, string $eventId = 'evt_fixture', string $intentId = 'pi_test_fixture', array $fields = []): array
    {
        // Build a Stripe success event that can be varied without rebuilding the local attempt fixture //
        return [
            'id' => $eventId,
            'object' => 'event',
            'type' => 'payment_intent.succeeded',
            'livemode' => false,
            'created' => now()->timestamp,
            'data' => ['object' => [
                'id' => $intentId,
                'object' => 'payment_intent',
                'status' => 'succeeded',
                'capture_method' => 'automatic',
                'amount_received' => (int) $payment->amount_minor,
                'currency' => 'eur',
                'metadata' => ['order_id' => (string) $payment->order_id, 'payment_ref' => $payment->request_key],
                ...$fields,
            ]],
        ];
    }

    private function sendEvent(array $event): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);

        return $this->sendRaw($body, $this->signature($body, time()));
    }

    private function sendRaw(string $body, string $signature): TestResponse
    {
        // Send the exact JSON body associated with the signature header //
        return $this->call('POST', '/api/webhooks/stripe', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => $signature,
        ], content: $body);
    }

    private function signature(string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, self::SIGNING_SECRET);
    }
}
