<?php

namespace App\Jobs;

use App\Models\PaymentEvent;
use App\Services\ProcessStripeCapture;
use App\Services\ProcessStripeDispute;
use App\Services\ProcessStripeRefund;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessStripeWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $eventId) {}

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(ProcessStripeCapture $processor, ProcessStripeRefund $refunds, ProcessStripeDispute $disputes): void
    {
        $type = PaymentEvent::findOrFail($this->eventId)->event_type;
        if (str_starts_with($type, 'charge.dispute.')) {
            $disputes->handle($this->eventId);
        } elseif (in_array($type, ['refund.created', 'refund.updated', 'refund.failed'], true)) {
            $refunds->handle($this->eventId);
        } else {
            $processor->handle($this->eventId);
        }
    }
}
