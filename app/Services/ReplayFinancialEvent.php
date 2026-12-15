<?php

namespace App\Services;

use App\Enums\FinancialRecord;
use App\Jobs\ProcessStripeWebhook;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ReplayFinancialEvent
{
    public function __construct(private FinancialAudit $audit) {}

    public function handle(int $id, User $actor): void
    {
        // Replay the stored platform event and audit the request before queueing work //
        DB::transaction(function () use ($id, $actor) {
            $event = PaymentEvent::lockForUpdate()->findOrFail($id);
            abort_unless($event->provider === Payment::STRIPE && $event->provider_account_ref === 'platform'
                && is_array($event->payload), 409, 'This event has no replayable Stripe payload.');

            if ($event->status === PaymentEvent::IGNORED) {
                $event->update(['status' => PaymentEvent::RECEIVED, 'processed_at' => null]);
            }

            $this->audit->record($actor, 'replay', FinancialRecord::Events, $id);
            ProcessStripeWebhook::dispatch($id)->afterCommit();
        }, attempts: 5);
    }
}
