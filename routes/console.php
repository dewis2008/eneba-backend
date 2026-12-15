<?php

use App\Enums\RefundStatus;
use App\Jobs\CloseStripeCheckoutSessions;
use App\Jobs\ReconcileStalledProviderOperations;
use App\Jobs\ReconcileStripeDispute;
use App\Jobs\ReleaseExpiredReservations;
use App\Jobs\SubmitStripeTransfer;
use App\Models\Order;
use App\Models\PaymentDispute;
use App\Models\Payout;
use App\Models\Seller;
use App\Models\StripePaymentCapture;
use App\Services\FulfillOrder;
use App\Services\ReverseUnusedCapture;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Backfill fulfillment for orders confirmed before automatic delivery //
Artisan::command('orders:fulfill-confirmed', function (FulfillOrder $fulfillment): void {
    Order::where('status', Order::CONFIRMED)->select('id')->eachById(fn (Order $order) => $fulfillment->handle($order->id));
})->purpose('Fulfill previously confirmed orders and post their sales');

// Return keys from expired orders to available inventory //
Schedule::job(new ReleaseExpiredReservations)->everyMinute();

// Close provider Checkout Sessions that outlast their local orders //
Schedule::job(new CloseStripeCheckoutSessions)->everyMinute();

// Recover eligible unused captures with a missing refund or submission job //
Artisan::command('refunds:reverse-unused-captures', function (ReverseUnusedCapture $reversals): void {
    StripePaymentCapture::whereIn('reconciliation_reason', StripePaymentCapture::REVERSIBLE_REASONS)
        ->where(fn ($captures) => $captures->doesntHave('refund')->orWhereHas('refund', fn ($refund) => $refund
            ->where('status', RefundStatus::Pending)
            ->whereNull('provider_refund_id')
            ->where(fn ($started) => $started->whereNull('submission_started_at')
                ->orWhere('submission_started_at', '>', now()->subHours(23)))))
        ->eachById(fn (StripePaymentCapture $capture) => $reversals->handle($capture));
})->purpose('Queue full refunds for unused captures and recover submissions missing a queue job');

Schedule::command('refunds:reverse-unused-captures')->everyFiveMinutes()->withoutOverlapping();

// Refresh Stripe objects for disputes still waiting on overlapping refunds //
Artisan::command('disputes:reconcile', function (): void {
    PaymentDispute::where('needs_reconciliation', true)->select('id')->eachById(
        fn (PaymentDispute $dispute) => ReconcileStripeDispute::dispatch($dispute->id),
    );
})->purpose('Retry Stripe reconciliation for disputes overlapping refunds');

Schedule::command('disputes:reconcile')->everyFiveMinutes()->withoutOverlapping();

// Resume debited transfers only while the stored provider request can be retried //
Artisan::command('transfers:submit-pending', function (): void {
    Payout::where('provider', Payout::PROVIDER)->where('status', Payout::PENDING)->whereNull('provider_payout_id')
        ->where(fn ($query) => $query->whereNull('submission_started_at')
            ->orWhere('submission_started_at', '>', now()->subHours(Payout::RETRY_HOURS)))
        ->whereExists(fn ($query) => $query->select('id')->from('seller_ledger_entries')
            ->whereColumn('payout_id', 'payouts.id')->where('kind', 'transfer'))
        ->whereIn('seller_id', Seller::active()->transfersAllowed()->select('id'))
        ->select('id')->eachById(fn (Payout $payout) => SubmitStripeTransfer::dispatch($payout->id));
})->purpose('Resume pending Stripe Transfers within the provider idempotency window');

Schedule::command('transfers:submit-pending')->everyFiveMinutes()->withoutOverlapping();

// Scan for accepted provider work that did not finish in the normal queue flow //
Schedule::job(new ReconcileStalledProviderOperations)->everyFiveMinutes();
