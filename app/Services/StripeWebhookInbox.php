<?php

namespace App\Services;

use App\Jobs\ProcessStripeWebhook;
use App\Models\Payment;
use App\Models\PaymentEvent;
use SensitiveParameter;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use UnexpectedValueException;

class StripeWebhookInbox
{
    public function receive(#[SensitiveParameter] string $body, string $signature): void
    {
        // Check the configured provider mode and verify the signature against the original request body //
        $secret = config('services.stripe.webhook_secret');
        $apiKey = config('services.stripe.secret');
        abort_unless(
            is_string($secret) && str_starts_with($secret, 'whsec_') && is_string($apiKey)
                && preg_match('/\A(?:sk|rk)_(test|live)_/', $apiKey, $mode) === 1,
            503,
            'Stripe webhooks are unavailable.',
        );
        abort_if(strlen($body) > 1024 * 1024, 413, 'Stripe event is too large.');
        abort_unless(str_starts_with(ltrim($body), '{'), 400, 'Invalid Stripe webhook.');

        try {
            $event = Webhook::constructEvent($body, $signature, $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            abort(400, 'Invalid Stripe webhook.');
        }

        $this->storePlatformEvent($event, $mode[1] === 'live');
    }

    public function storePlatformEvent(Event $event, bool $liveMode): void
    {
        // Accept platform events and deduplicate them by Stripe event ID //
        abort_unless(
            $event->object === 'event' && $event->livemode === $liveMode && ! isset($event->account)
                && is_string($event->id) && str_starts_with($event->id, 'evt_') && strlen($event->id) <= 191
                && is_string($event->type) && $event->type !== '' && strlen($event->type) <= 100,
            400,
            'Unexpected Stripe event.',
        );

        $stored = PaymentEvent::firstOrCreate([
            'provider' => Payment::STRIPE,
            'provider_account_ref' => 'platform',
            'provider_event_id' => $event->id,
        ], [
            'event_type' => $event->type,
            'status' => PaymentEvent::RECEIVED,
            'payload' => $event->toArray(),
        ]);

        // Queue only events that still need to be processed //
        if ($stored->status === PaymentEvent::RECEIVED) {
            ProcessStripeWebhook::dispatch($stored->id)->afterCommit();
        }
    }
}
