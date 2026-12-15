<?php

namespace Tests\Feature;

use App\Jobs\CloseStripeCheckoutSessions;
use App\Jobs\CreateStripeCheckoutSession;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeCheckoutGateway;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

class StripeCheckoutTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_buyer_can_queue_checkout_and_poll_the_test_mode_session(): void
    {
        // Fake Stripe's response so the queued attempt can be followed from pending to ready //
        config(['services.stripe.secret' => 'sk_test_fixture']);
        Queue::fake([CreateStripeCheckoutSession::class]);
        $order = $this->order();
        $this->actingAs(User::findOrFail($order->user_id), 'web');

        $url = "/api/orders/{$order->id}/payments";
        $paymentId = $this->postJson($url, ['amount_minor' => 1])
            ->assertAccepted()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.amount_minor', 1250)
            ->json('data.id');
        $this->postJson($url)->assertAccepted()->assertJsonPath('data.id', $paymentId);
        Queue::assertPushed(CreateStripeCheckoutSession::class, fn ($job) => $job->paymentId === $paymentId);
        $this->assertDatabaseCount('payments', 1);

        $payment = Payment::findOrFail($paymentId);
        $http = Mockery::mock(ClientInterface::class);
        $http->shouldReceive('request')->once()->withArgs(function ($method, $url, $headers, $params) use ($payment, $order) {
            $this->assertSame('post', $method);
            $this->assertSame('https://api.stripe.com/v1/checkout/sessions', $url);
            $this->assertContains('Idempotency-Key: checkout-session:'.$payment->request_key, $headers);
            $this->assertSame($payment->request_key, $params['payment_intent_data']['metadata']['payment_ref']);
            $this->assertSame((string) $order->id, $params['payment_intent_data']['metadata']['order_id']);
            $this->assertSame('automatic', $params['payment_intent_data']['capture_method']);
            $this->assertSame(['card'], $params['payment_method_types']);
            $this->assertSame('false', $params['adaptive_pricing']['enabled']);
            $this->assertSame(1250, $params['line_items'][0]['price_data']['unit_amount']);

            return true;
        })->andReturn([json_encode([
            'id' => 'cs_test_fixture',
            'object' => 'checkout.session',
            'status' => 'open',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_fixture',
        ], JSON_THROW_ON_ERROR), 200, []]);

        $original = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($http);

        try {
            app()->call([new CreateStripeCheckoutSession($paymentId), 'handle']);
            app()->call([new CreateStripeCheckoutSession($paymentId), 'handle']);
        } finally {
            ApiRequestor::setHttpClient($original);
        }

        $this->getJson("{$url}/{$paymentId}")->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.com/c/pay/cs_test_fixture');
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'checkout_session_id' => 'cs_test_fixture']);

        $this->travel(15)->minutes();
        $this->getJson("{$url}/{$paymentId}")->assertOk()
            ->assertJsonPath('data.status', 'expired')->assertJsonPath('data.checkout_url', null);
        $this->postJson($url)->assertConflict();

        $gateway = Mockery::mock(StripeCheckoutGateway::class);
        $gateway->shouldReceive('close')->once()->with('cs_test_fixture');
        (new CloseStripeCheckoutSessions)->handle($gateway);
        (new CloseStripeCheckoutSessions)->handle($gateway);
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'expired']);
        $this->assertNotNull($payment->fresh()->checkout_closed_at);
    }

    public function test_payment_attempts_are_scoped_to_the_buyer_and_order(): void
    {
        // Create separate buyers and orders to check both payment lookup boundaries //
        config(['services.stripe.secret' => 'sk_test_fixture']);
        Queue::fake();
        $order = $this->order();
        $buyer = User::findOrFail($order->user_id);
        $anotherOrder = $this->order($buyer);

        $this->actingAs($buyer, 'web');
        $payment = $this->postJson("/api/orders/{$order->id}/payments")->assertAccepted()->json('data.id');
        $this->getJson("/api/orders/{$anotherOrder->id}/payments/{$payment}")->assertNotFound();

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(), 'web');
        $this->getJson("/api/orders/{$order->id}/payments/{$payment}")->assertNotFound();
        $this->postJson("/api/orders/{$order->id}/payments")->assertNotFound();
    }

    private function order(?User $buyer = null): Order
    {
        return Order::create([
            'user_id' => ($buyer ?? User::factory()->create())->id,
            'status' => Order::PENDING,
            'currency' => 'EUR',
            'total_minor' => 1250,
            'expires_at' => now()->addMinutes(15),
        ]);
    }
}
