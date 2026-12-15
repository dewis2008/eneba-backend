<?php

namespace Tests\Feature;

use App\Enums\FinancialRecord;
use App\Jobs\CreateStripeCheckoutSession;
use App\Jobs\ProcessStripeWebhook;
use App\Jobs\ReconcileStalledProviderOperations;
use App\Jobs\ReconcileStripeOperation;
use App\Jobs\SubmitStripeRefund;
use App\Jobs\SubmitStripeTransfer;
use App\Models\PaymentEvent;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Fixtures\RecoverablePaymentRecords;
use Tests\Fixtures\RefundRecords;
use Tests\Fixtures\SellerTransferRecords;
use Tests\TestCase;

class ProviderOperationRecoveryTest extends TestCase
{
    use LazilyRefreshDatabase, RecoverablePaymentRecords, RefundRecords, SellerTransferRecords;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fixture']);
        Queue::fake([ReconcileStripeOperation::class, SubmitStripeRefund::class, SubmitStripeTransfer::class, CreateStripeCheckoutSession::class, ProcessStripeWebhook::class]);
    }

    public function test_an_expired_refund_submission_is_looked_up_and_settled_using_its_original_reference(): void
    {
        // Age the submission past the retry window and match Stripe metadata to the saved refund //
        $fixture = $this->refundableOrder();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'web')->postJson("/api/admin/orders/{$fixture['order']}/refunds", [
            'items' => [['order_item_id' => $fixture['item'], 'amount_minor' => 200]],
        ], ['Idempotency-Key' => 'recover-refund'])->assertAccepted();
        $refund = Refund::sole();
        $refund->forceFill(['submission_started_at' => now()->subDay(), 'updated_at' => now()->subDay()])->save();
        (new ReconcileStalledProviderOperations)->handle();
        Queue::assertPushed(SubmitStripeRefund::class, 1);
        Queue::assertPushed(ReconcileStripeOperation::class, fn ($job) => $job->record === FinancialRecord::Refunds && $job->id === $refund->id);

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(
            fn ($method, $url, $headers, $params) => $method === 'get' && $url === 'https://api.stripe.com/v1/refunds'
                && $params['payment_intent'] === $fixture['payment']->provider_payment_id,
        )->andReturn($this->listResponse([[
            'id' => 're_recovered', 'object' => 'refund', 'status' => 'succeeded', 'currency' => 'eur', 'amount' => 200,
            'payment_intent' => $refund->stripeIntentId(), 'metadata' => ['refund_ref' => $refund->request_key],
        ]]));

        $this->usingStripe($http, function () use ($refund) {
            $this->reconcile(FinancialRecord::Refunds, $refund->id);
            $this->reconcile(FinancialRecord::Refunds, $refund->id);
        });

        $this->assertDatabaseHas('refunds', ['id' => $refund->id, 'status' => 'succeeded', 'provider_recovery_status' => 'matched']);
        $this->assertDatabaseCount('seller_ledger_entries', 1);
        $this->assertDatabaseHas('seller_ledger_entries', ['kind' => 'refund']);
    }

    public function test_unknown_outdated_transfers_keep_their_debit_until_a_matching_provider_receipt_is_found(): void
    {
        // Start with a debited payout and return mismatched receipts before the matching one //
        $seller = $this->connectedSeller(User::factory()->create(), 'recovery-shop');
        $payout = Payout::create([
            'seller_id' => $seller->id, 'provider' => Payout::PROVIDER, 'provider_account_id' => $seller->provider_account_id,
            'request_key' => (string) Str::uuid(), 'status' => Payout::PENDING, 'amount_minor' => 700, 'currency' => 'EUR',
            'submission_started_at' => now()->subDay(),
        ]);
        DB::table('seller_ledger_entries')->insert([
            'seller_id' => $seller->id, 'payout_id' => $payout->id, 'kind' => 'transfer', 'amount_minor' => -700,
            'currency' => 'EUR', 'source_key' => "transfer:payout:{$payout->id}", 'available_at' => now(), 'created_at' => now(),
        ]);

        (new ReconcileStalledProviderOperations)->handle();
        Queue::assertPushed(ReconcileStripeOperation::class, fn ($job) => $job->record === FinancialRecord::Transfers && $job->id === $payout->id);
        Queue::assertNotPushed(SubmitStripeTransfer::class);

        $http = Mockery::mock(ClientInterface::class);
        $matchesLookup = fn ($method, $url, $headers, $params) => $method === 'get' && $url === 'https://api.stripe.com/v1/transfers'
            && $params['destination'] === $payout->provider_account_id;
        $receipt = [
            'id' => 'tr_recovered', 'object' => 'transfer', 'livemode' => false, 'currency' => 'eur', 'amount' => 700,
            'destination' => $payout->provider_account_id, 'metadata' => ['transfer_ref' => $payout->request_key],
            'reversed' => true, 'amount_reversed' => 700,
        ];
        $http->shouldReceive('request')->twice()->withArgs($matchesLookup)->andReturn(
            $this->listResponse([]),
            $this->listResponse([$receipt]),
        );

        $this->usingStripe($http, function () use ($payout, $seller) {
            $this->reconcile(FinancialRecord::Transfers, $payout->id);
            $this->assertDatabaseHas('payouts', ['id' => $payout->id, 'status' => 'pending', 'provider_recovery_status' => 'unresolved']);
            $this->assertSame(300, (int) DB::table('seller_ledger_entries')->where('seller_id', $seller->id)->sum('amount_minor'));

            $this->reconcile(FinancialRecord::Transfers, $payout->id);
            $this->reconcile(FinancialRecord::Transfers, $payout->id);
        });

        $this->assertDatabaseHas('payouts', ['id' => $payout->id, 'status' => 'reversed', 'provider_payout_id' => 'tr_recovered']);
        $this->assertSame(1000, (int) DB::table('seller_ledger_entries')->where('seller_id', $seller->id)->sum('amount_minor'));
    }

    public function test_an_expired_checkout_attempt_recovers_the_original_stripe_capture_event(): void
    {
        // Recover a paid session using the original success event and provider timestamp //
        $payment = $this->reservedPayment('old-checkout', hoursOld: 24);
        $intentId = 'pi_checkout_recovery';
        $event = $this->successEvent($payment, 'evt_checkout_recovery', $intentId);
        $session = [
            'id' => 'cs_test_recovered', 'object' => 'checkout.session', 'mode' => 'payment',
            'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => $intentId, 'url' => null,
            'livemode' => false, 'amount_total' => 1000, 'currency' => 'eur',
            'client_reference_id' => $payment->request_key, 'created' => $payment->created_at->timestamp,
            'expires_at' => $payment->created_at->copy()->addDay()->timestamp,
            'metadata' => ['payment_ref' => $payment->request_key, 'order_id' => (string) $payment->order_id],
        ];
        (new ReconcileStalledProviderOperations)->handle();
        Queue::assertNotPushed(CreateStripeCheckoutSession::class);
        Queue::assertPushed(ReconcileStripeOperation::class, fn ($job) => $job->record === FinancialRecord::Payments && $job->id === $payment->id);

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && $url === 'https://api.stripe.com/v1/checkout/sessions')
            ->andReturn($this->listResponse([$session]));
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && $url === 'https://api.stripe.com/v1/events')
            ->andReturn($this->listResponse([$event]));

        $this->usingStripe($http, fn () => $this->reconcile(FinancialRecord::Payments, $payment->id));
        $accepted = PaymentEvent::where('provider_event_id', $event['id'])->sole();
        Queue::assertPushed(ProcessStripeWebhook::class, fn ($job) => $job->eventId === $accepted->id);
        app()->call([new ProcessStripeWebhook($accepted->id), 'handle']);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id, 'status' => 'paid', 'provider_payment_id' => $intentId, 'checkout_session_id' => $session['id'],
            'provider_recovery_status' => 'matched',
        ]);
        $this->assertDatabaseHas('stripe_payment_captures', [
            'payment_id' => $payment->id, 'captured_at' => $payment->created_at->addSeconds(1)->toDateTimeString(),
        ]);
    }

    private function reconcile(FinancialRecord $record, int $id): void
    {
        app()->call([new ReconcileStripeOperation($record, $id), 'handle']);
    }

    private function listResponse(array $data): array
    {
        return [json_encode(['object' => 'list', 'data' => $data, 'has_more' => false], JSON_THROW_ON_ERROR), 200, []];
    }

    private function usingStripe(ClientInterface $http, callable $callback): void
    {
        // Swap in the stubbed Stripe transport and restore the original client afterward //
        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            $callback();
        } finally {
            ApiRequestor::setHttpClient($original);
        }
    }
}
