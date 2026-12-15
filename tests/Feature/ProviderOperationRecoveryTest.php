<?php

namespace Tests\Feature;

use App\Jobs\CreateStripeCheckoutSession;
use App\Jobs\ProcessStripeWebhook;
use App\Jobs\ReconcileStalledProviderOperations;
use App\Jobs\ReconcileStripeCheckout;
use App\Jobs\ReverseUnusedStripeCapture;
use App\Models\PaymentEvent;
use App\Models\StripePaymentCapture;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\Fixtures\RecoverablePaymentRecords;
use Tests\TestCase;

class ProviderOperationRecoveryTest extends TestCase
{
    use LazilyRefreshDatabase, RecoverablePaymentRecords;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fixture']);
        Queue::fake([ReconcileStripeCheckout::class, CreateStripeCheckoutSession::class, ProcessStripeWebhook::class]);
    }

    public function test_an_expired_checkout_attempt_recovers_the_original_stripe_capture_event(): void
    {
        // Recover a paid session using the original success event and provider timestamp //
        $payment = $this->reservedPayment('old-checkout', hoursOld: 24);
        $payment->newQuery()->whereKey($payment->id)->toBase()->update(['checkout_submission_started_at' => $payment->created_at]);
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
        Queue::assertPushed(ReconcileStripeCheckout::class, fn ($job) => $job->paymentId === $payment->id);

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && $url === 'https://api.stripe.com/v1/checkout/sessions')
            ->andReturn($this->listResponse([$session]));
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url) => $method === 'get' && $url === 'https://api.stripe.com/v1/events')
            ->andReturn($this->listResponse([$event]));

        $this->usingStripe($http, fn () => app()->call([new ReconcileStripeCheckout($payment->id), 'handle']));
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

    public function test_an_old_automatic_reversal_recovers_its_original_refund_without_resubmitting(): void
    {
        $payment = $this->reservedPayment('old-capture');
        $event = PaymentEvent::create([
            'provider' => 'stripe', 'provider_event_id' => 'evt_old_capture',
            'event_type' => 'payment_intent.succeeded', 'status' => PaymentEvent::PROCESSED,
        ]);
        $capture = StripePaymentCapture::create([
            'payment_id' => $payment->id, 'order_id' => $payment->order_id, 'payment_event_id' => $event->id,
            'stripe_intent_id' => 'pi_old_capture', 'amount_minor' => 1000, 'currency' => 'EUR',
            'captured_at' => now()->subDay(), 'reconciliation_reason' => 'late_capture',
        ]);
        $capture->forceFill(['reversal_started_at' => now()->subDay(), 'reversal_request_key' => 'original-reference'])->save();

        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(fn ($method, $url, $headers, $params) => $method === 'get' && $url === 'https://api.stripe.com/v1/refunds' && $params['payment_intent'] === 'pi_old_capture'
        )->andReturn($this->listResponse([[
            'id' => 're_old_capture', 'object' => 'refund', 'status' => 'succeeded',
            'payment_intent' => 'pi_old_capture', 'amount' => 1000, 'currency' => 'eur',
            'metadata' => ['refund_ref' => 'original-reference'],
        ]]));

        $this->usingStripe($http, fn () => app()->call([new ReverseUnusedStripeCapture($capture->id), 'handle']));
        $this->assertDatabaseHas('stripe_payment_captures', [
            'id' => $capture->id, 'reversal_refund_id' => 're_old_capture', 'reversal_status' => 'succeeded',
        ]);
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
