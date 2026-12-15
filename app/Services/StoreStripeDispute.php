<?php

namespace App\Services;

use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\Seller;
use Illuminate\Support\Carbon;

class StoreStripeDispute
{
    public function __construct(private DisputeLedger $ledger) {}

    public function apply(Payment $payment, array $snapshot, Carbon $observedAt, bool $authoritative = false): ?PaymentDispute
    {
        // Validate the provider snapshot before applying its status, amounts, and timestamps //
        $id = $snapshot['id'] ?? null;
        $amount = $snapshot['amount'] ?? null;
        $currency = $snapshot['currency'] ?? null;
        $opened = $snapshot['created'] ?? null;
        $providerStatus = $snapshot['status'] ?? null;

        $status = match ($providerStatus) {
            'needs_response', 'under_review', 'appeal_needs_response', 'appeal_under_review',
            'warning_needs_response', 'warning_under_review' => PaymentDispute::OPEN,
            'won' => PaymentDispute::WON,
            'lost' => PaymentDispute::LOST,
            'warning_closed', 'prevented' => PaymentDispute::VOID,
            default => null,
        };

        if (($snapshot['object'] ?? null) !== 'dispute' || ! is_string($id) || ! preg_match('/\Adu_[A-Za-z0-9_]{1,188}\z/', $id)
            || ! is_int($amount) || $amount < 1 || ! is_string($currency) || ! preg_match('/\A[a-z]{3}\z/', $currency)
            || ! is_int($opened) || $opened < 1 || $opened > $observedAt->timestamp || $status === null) {
            return null;
        }

        $intentId = self::intentId($snapshot);
        $dispute = PaymentDispute::where('payment_id', $payment->id)->where('provider_dispute_id', $id)->lockForUpdate()->first()
            ?? new PaymentDispute(['payment_id' => $payment->id, 'provider_dispute_id' => $id, 'fee_minor' => 0]);

        // Track withdrawal fees separately from the disputed amount //
        $transactions = $snapshot['balance_transactions'] ?? [];
        [$fee, $feeCurrency] = $this->withdrawalFee(is_array($transactions) ? $transactions : []);
        if ($fee !== null && ($dispute->fee_currency === null || $dispute->fee_currency === $feeCurrency)) {
            $dispute->fill(['fee_minor' => max($fee, $dispute->fee_minor), 'fee_currency' => $feeCurrency]);
        }

        // Ignore stale status changes while keeping any newly observed withdrawal fee //
        if (! $authoritative && $dispute->provider_observed_at !== null
            && ($observedAt->lt($dispute->provider_observed_at)
                || ($observedAt->eq($dispute->provider_observed_at) && $dispute->status !== PaymentDispute::OPEN && $status === PaymentDispute::OPEN))) {
            $dispute->save();

            return $dispute;
        }

        $dispute->fill([
            'stripe_intent_id' => $intentId,
            'status' => $status,
            'provider_status' => $providerStatus,
            'amount_minor' => $amount,
            'currency' => strtoupper($currency),
            'opened_at' => Carbon::createFromTimestampUTC($opened),
            'resolved_at' => $status === PaymentDispute::OPEN ? null : ($dispute->status === $status ? $dispute->resolved_at : $observedAt),
            'provider_observed_at' => $observedAt,
        ])->save();

        if ($payment->order->confirmed_payment_id !== $payment->id || $intentId !== $payment->provider_payment_id) {
            return $dispute;
        }

        // Hold affected sellers when a pending refund overlaps a formal dispute //
        $pending = in_array($providerStatus, PaymentDispute::FORMAL_STATUSES, true) && $this->holdPendingRefunds($payment, $dispute);

        if (! $pending && $payment->disputes()->where('needs_reconciliation', true)->lockForUpdate()->first(['id']) === null) {
            $this->ledger->settle($payment, $dispute, $observedAt);
        }

        return $dispute;
    }

    public static function intentId(array $snapshot): ?string
    {
        $intent = $snapshot['payment_intent'] ?? null;
        $intent = is_array($intent) ? ($intent['id'] ?? null) : $intent;

        return is_string($intent) && preg_match('/\Api_[A-Za-z0-9_]{1,188}\z/', $intent) ? $intent : null;
    }

    private function holdPendingRefunds(Payment $payment, PaymentDispute $dispute): bool
    {
        $refunds = $payment->refunds()->whereNull('stripe_payment_capture_id')->where('status', RefundStatus::Pending)
            ->orderBy('id')->lockForUpdate()->with('items:id,refund_id,seller_id')->get();

        if ($refunds->isEmpty()) {
            return false;
        }

        $dispute->update([
            'needs_reconciliation' => true,
            'overlap_refund_ids' => array_values(array_unique([...($dispute->overlap_refund_ids ?? []), ...$refunds->modelKeys()])),
        ]);

        // Scope transfer holds to sellers whose proceeds are tied to the pending refunds //
        $sellers = $refunds->flatMap(fn ($refund) => $refund->items->isEmpty()
            ? $payment->order->sellerOrders()->pluck('seller_id')
            : $refund->items->pluck('seller_id'))->unique();
        Seller::whereKey($sellers->all())->orderBy('id')->lockForUpdate()->get(['id']);

        foreach ($sellers as $seller) {
            $dispute->holds()->updateOrCreate(['seller_id' => $seller], ['released_at' => null]);
        }

        return true;
    }

    private function withdrawalFee(array $transactions): array
    {
        $fee = null;
        $currency = null;

        foreach ($transactions as $transaction) {
            if (is_array($transaction) && ($transaction['amount'] ?? 0) < 0 && is_int($transaction['fee'] ?? null)
                && $transaction['fee'] >= 0 && is_string($transaction['currency'] ?? null)
                && preg_match('/\A[a-z]{3}\z/', $transaction['currency'])) {
                $currency ??= strtoupper($transaction['currency']);
                if ($currency === strtoupper($transaction['currency'])) {
                    $fee = ($fee ?? 0) + $transaction['fee'];
                }
            }
        }

        return [$fee, $currency];
    }
}
