<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Stripe\Checkout\Session;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

class StripeCheckoutGateway
{
    public function create(Order $order, Payment $payment): Session
    {
        // Create the Stripe session with matching order and attempt references on the payment intent //
        $frontend = rtrim(Config::string('app.frontend_url'), '/');
        $returnUrl = $frontend."/orders/{$order->id}?payment={$payment->id}";
        $metadata = ['payment_ref' => $payment->request_key, 'order_id' => (string) $order->id];

        return $this->client()->checkout->sessions->create([
            'mode' => 'payment',
            'adaptive_pricing' => ['enabled' => false],
            'payment_method_types' => ['card'],
            'client_reference_id' => $payment->request_key,
            'success_url' => $returnUrl.'&checkout=success',
            'cancel_url' => $returnUrl.'&checkout=cancelled',
            'metadata' => $metadata,
            'payment_intent_data' => ['capture_method' => 'automatic', 'metadata' => $metadata],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => strtolower($payment->currency),
                    'unit_amount' => (int) $payment->amount_minor,
                    'product_data' => ['name' => "Order #{$order->id}"],
                ],
            ]],
        ], ['idempotency_key' => 'checkout-session:'.$payment->request_key]);
    }

    public function close(string $sessionId): void
    {
        // Treat a session that already closed during the request as complete //
        $sessions = $this->client()->checkout->sessions;

        if ($sessions->retrieve($sessionId)->status !== 'open') {
            return;
        }

        try {
            $sessions->expire($sessionId, [], ['idempotency_key' => 'expire-session:'.$sessionId]);
        } catch (InvalidRequestException $exception) {
            if ($sessions->retrieve($sessionId)->status === 'open') {
                throw $exception;
            }
        }
    }

    public function client(): StripeClient
    {
        $key = self::testKey() ?? throw new RuntimeException('Configure a Stripe test-mode secret key.');

        return new StripeClient($key);
    }

    public static function testKey(): ?string
    {
        $key = Config::get('services.stripe.secret');

        return is_string($key) && preg_match('/\A(?:sk|rk)_test_\S+\z/', $key) === 1 ? $key : null;
    }
}
