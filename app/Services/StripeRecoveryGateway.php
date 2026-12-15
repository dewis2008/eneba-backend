<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Payout;
use App\Models\Refund;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\StripeClient;

class StripeRecoveryGateway
{
    public const RETRY_HOURS = 23;

    public function refund(Refund $refund): ?array
    {
        // Retrieve an existing provider refund or search the payment intent by request reference //
        $stripe = $this->client();
        if ($refund->provider_refund_id !== null) {
            return $stripe->refunds->retrieve($refund->provider_refund_id)->toArray();
        }

        $intent = $refund->stripeIntentId();
        if ($intent === null) {
            return null;
        }

        $refunds = $stripe->refunds->all(['payment_intent' => $intent, 'limit' => 100]);
        foreach ($refunds->autoPagingIterator() as $candidate) {
            if ($candidate->metadata?->refund_ref === $refund->request_key) {
                return $candidate->toArray();
            }
        }

        return null;
    }

    public function transfer(Payout $payout): ?array
    {
        // Search recent test-mode transfers scoped to the saved destination //
        if ($this->liveMode()) {
            return null;
        }

        $transfers = $this->client()->transfers->all([
            'destination' => $payout->provider_account_id,
            'created' => ['gte' => $payout->submission_started_at->subMinutes(5)->timestamp],
            'limit' => 100,
        ]);
        foreach ($transfers->autoPagingIterator() as $candidate) {
            if ($candidate->metadata?->transfer_ref === $payout->request_key) {
                return $candidate->toArray();
            }
        }

        return null;
    }

    public function checkout(Payment $payment): ?Session
    {
        // Verify a known session or search around the local reservation window //
        $sessions = $this->client()->checkout->sessions;

        if ($payment->checkout_session_id !== null) {
            $session = $sessions->retrieve($payment->checkout_session_id);

            return $this->matchesCheckout($session, $payment) ? $session : null;
        }

        $started = $payment->checkout_submission_started_at ?? $payment->created_at;
        $results = $sessions->all([
            'created' => [
                'gte' => $started->toImmutable()->subMinutes(5)->timestamp,
                'lte' => $payment->order->expires_at->toImmutable()->addMinutes(5)->timestamp,
            ],
            'limit' => 100,
        ]);

        foreach ($results->autoPagingIterator() as $session) {
            if ($this->matchesCheckout($session, $payment)) {
                return $session;
            }
        }

        return null;
    }

    public function captureEvent(Payment $payment, Session $session): ?Event
    {
        // Find Stripe's original success event so recovery preserves the capture timestamp //
        if ($session->payment_status !== 'paid' || ! is_string($session->payment_intent)) {
            return null;
        }

        $events = $this->client()->events->all([
            'type' => 'payment_intent.succeeded',
            'created' => ['gte' => $session->created, 'lte' => $session->expires_at + 300],
            'limit' => 100,
        ]);

        foreach ($events->autoPagingIterator() as $event) {
            $intent = $event->data?->object;
            if ($event->type === 'payment_intent.succeeded' && $intent?->id === $session->payment_intent
                && $intent?->metadata?->payment_ref === $payment->request_key) {
                return $event;
            }
        }

        return null;
    }

    private function matchesCheckout(Session $session, Payment $payment): bool
    {
        // Match the local identity, provider mode, amount, and currency before applying a session //
        return $session->metadata?->payment_ref === $payment->request_key
            && $session->metadata?->order_id === (string) $payment->order_id
            && $session->client_reference_id === $payment->request_key
            && $session->mode === 'payment' && $session->livemode === $this->liveMode()
            && $session->amount_total === $payment->amount_minor
            && $session->currency === strtolower($payment->currency);
    }

    public function liveMode(): bool
    {
        $key = Config::string('services.stripe.secret');
        if (preg_match('/\A(?:sk|rk)_(test|live)_/', $key, $mode) !== 1) {
            throw new RuntimeException('Stripe recovery is unavailable without a configured platform key.');
        }

        return $mode[1] === 'live';
    }

    private function client(): StripeClient
    {
        return new StripeClient(Config::string('services.stripe.secret'));
    }
}
