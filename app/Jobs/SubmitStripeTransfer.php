<?php

namespace App\Jobs;

use App\Enums\SellerStatus;
use App\Models\Payout;
use App\Models\Seller;
use App\Services\SettleStripeTransfer;
use App\Services\StripeTransferGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Stripe\Exception\InvalidRequestException;

class SubmitStripeTransfer implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public readonly int $payoutId) {}

    public function middleware(): array
    {
        // Prevent competing workers from submitting the same payout at once //
        return [(new WithoutOverlapping((string) $this->payoutId))->dontRelease()->expireAfter(120)];
    }

    public function backoff(): array
    {
        return [15, 60, 120, 300];
    }

    public function handle(StripeTransferGateway $stripe, SettleStripeTransfer $settlement): void
    {
        $payout = Payout::findOrFail($this->payoutId);
        $claim = $this->claim($payout);

        if ($claim === null) {
            return;
        }

        [$payout, $firstAttempt] = $claim;

        try {
            $receipt = $stripe->create($payout);
        } catch (InvalidRequestException $error) {
            // A fresh rejection on a retry does not establish what happened to the original request.
            $replayed = ($error->getHttpHeaders()['idempotent-replayed'] ?? null) === 'true';
            if (($firstAttempt || $replayed) && in_array($error->getHttpStatus(), [400, 404], true)
                && in_array($error->getStripeCode(), ['balance_insufficient', 'account_invalid', 'currency_not_supported', 'amount_too_small', 'amount_too_large'], true)) {
                $settlement->fail($payout);

                return;
            }

            throw $error;
        }

        if (! $settlement->record($payout, $receipt)) {
            throw new RuntimeException('Unexpected Stripe transfer receipt.');
        }
    }

    private function claim(Payout $payout): ?array
    {
        // Read the seller hold and the pending payout together before sending the request //
        return DB::transaction(function () use ($payout): ?array {
            $seller = Seller::lockForUpdate()->findOrFail($payout->seller_id);
            $payout = Payout::lockForUpdate()->findOrFail($payout->id);

            if ($payout->provider !== Payout::PROVIDER || $payout->status !== Payout::PENDING
                || $payout->provider_payout_id !== null
                || $payout->submission_started_at?->lte(now()->subHours(Payout::RETRY_HOURS))
                || $seller->status !== SellerStatus::Active || $seller->transfersPaused()
                || $seller->payout_provider !== Payout::PROVIDER || $seller->provider_account_id !== $payout->provider_account_id
                || ! DB::table('seller_ledger_entries')->where('source_key', "transfer:payout:{$payout->id}")->exists()) {
                return null;
            }

            $firstAttempt = $payout->submission_started_at === null;

            // Save the first submission time before contacting Stripe //
            if ($firstAttempt) {
                $payout->update(['submission_started_at' => now()]);
            }

            return [$payout, $firstAttempt];
        }, attempts: 5);
    }
}
