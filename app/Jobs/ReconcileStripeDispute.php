<?php

namespace App\Jobs;

use App\Services\ReconcileDisputeRefunds;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ReconcileStripeDispute implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $disputeId) {}

    public function uniqueId(): string
    {
        // Deduplicate queued reconciliation for the same dispute //
        return (string) $this->disputeId;
    }

    public function backoff(): array
    {
        return [5, 15, 30, 60];
    }

    public function handle(ReconcileDisputeRefunds $reconciler): void
    {
        // Refresh Stripe state before releasing the competing refund or dispute adjustments //
        $reconciler->handle($this->disputeId);
    }
}
