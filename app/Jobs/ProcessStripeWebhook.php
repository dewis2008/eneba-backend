<?php

namespace App\Jobs;

use App\Services\ProcessStripePayment;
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

    public function handle(ProcessStripePayment $processor): void
    {
        $processor->handle($this->eventId);
    }
}
