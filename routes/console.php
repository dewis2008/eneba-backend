<?php

use App\Enums\RefundStatus;
use App\Jobs\CloseStripeCheckoutSessions;
use App\Jobs\ReconcileStripeDispute;
use App\Jobs\ReleaseExpiredReservations;
use App\Models\Order;
use App\Models\PaymentDispute;
use App\Models\StripePaymentCapture;
use App\Services\FulfillOrder;
use App\Services\ReverseUnusedCapture;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('orders:fulfill-confirmed', function (FulfillOrder $fulfillment): void {
    Order::where('status', Order::CONFIRMED)->select('id')->eachById(fn (Order $order) => $fulfillment->handle($order->id));
})->purpose('Fulfill previously confirmed orders and post their sales');

Schedule::job(new ReleaseExpiredReservations)->everyMinute();

Schedule::job(new CloseStripeCheckoutSessions)->everyMinute();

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

Artisan::command('disputes:reconcile', function (): void {
    PaymentDispute::where('needs_reconciliation', true)->select('id')->eachById(
        fn (PaymentDispute $dispute) => ReconcileStripeDispute::dispatch($dispute->id),
    );
})->purpose('Retry Stripe reconciliation for disputes overlapping refunds');

Schedule::command('disputes:reconcile')->everyFiveMinutes()->withoutOverlapping();
