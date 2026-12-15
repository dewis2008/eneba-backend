<?php

namespace App\Services;

use App\Enums\RefundStatus;
use App\Jobs\SubmitStripeRefund;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StripePaymentCapture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReverseUnusedCapture
{
    public function handle(StripePaymentCapture $capture): void
    {
        // Automatically reverse only late or additional captures eligible for a full refund //
        if (! in_array($capture->reconciliation_reason, StripePaymentCapture::REVERSIBLE_REASONS, true)) {
            return;
        }

        DB::transaction(function () use ($capture): void {
            Payment::lockForUpdate()->findOrFail($capture->payment_id);

            // Keep one refund per unused capture so retries cannot reserve it twice //
            $refund = Refund::firstOrCreate(['stripe_payment_capture_id' => $capture->id], [
                'payment_id' => $capture->payment_id,
                'order_id' => $capture->order_id,
                'status' => RefundStatus::Pending,
                'amount_minor' => $capture->amount_minor,
                'reason' => $capture->reconciliation_reason,
                'request_key' => (string) Str::uuid(),
            ]);

            if ($refund->status === RefundStatus::Pending && $refund->provider_refund_id === null
                && ! $refund->submission_started_at?->addHours(23)->isPast()) {
                SubmitStripeRefund::dispatch($refund->id)->afterCommit();
            }
        }, attempts: 5);
    }
}
