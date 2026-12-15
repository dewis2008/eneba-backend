<?php

namespace App\Services;

use App\Models\Payment;
use Stripe\Checkout\Session;
use Stripe\Event;

class StripeRecoveryGateway
{
    public const RETRY_HOURS = 23;

    public function __construct(private StripeCheckoutGateway $stripe) {}

    public function checkout(Payment $payment): ?Session
    {
        // Verify a known session or search around the local reservation window //
        $sessions = $this->stripe->client()->checkout->sessions;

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

        $events = $this->stripe->client()->events->all([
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
            && $session->mode === 'payment' && $session->livemode === false
            && $session->amount_total === $payment->amount_minor
            && $session->currency === strtolower($payment->currency);
    }
}
