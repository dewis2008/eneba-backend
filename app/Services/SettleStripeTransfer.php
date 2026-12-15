<?php

namespace App\Services;

use App\Models\Payout;
use App\Models\Seller;
use Illuminate\Support\Facades\DB;

class SettleStripeTransfer
{
    public function __construct(private SellerTransfers $transfers) {}

    public function record(Payout $payout, array $receipt): bool
    {
        // Match the receipt against the saved payout while its seller balance is locked //
        return DB::transaction(function () use ($payout, $receipt): bool {
            Seller::lockForUpdate()->findOrFail($payout->seller_id);
            $payout = Payout::lockForUpdate()->findOrFail($payout->id);
            $id = $receipt['id'] ?? null;

            if ($payout->provider !== Payout::PROVIDER || $payout->submission_started_at === null
                || $payout->status === Payout::FAILED
                || ! is_string($id) || ! preg_match('/\Atr_[A-Za-z0-9_]{1,188}\z/', $id)
                || ($payout->provider_payout_id !== null && $payout->provider_payout_id !== $id)
                || ($receipt['object'] ?? null) !== 'transfer' || ($receipt['livemode'] ?? null) !== false
                || ($receipt['destination'] ?? null) !== $payout->provider_account_id
                || ($receipt['metadata']['transfer_ref'] ?? null) !== $payout->request_key
                || ($receipt['currency'] ?? null) !== strtolower($payout->currency)
                || ($receipt['amount'] ?? null) !== $payout->amount_minor) {
                return false;
            }

            // Leave a full reversal final even if its creation receipt arrives later //
            if ($payout->status === Payout::REVERSED) {
                return true;
            }

            $reversed = ($receipt['reversed'] ?? null) === true && ($receipt['amount_reversed'] ?? null) === $payout->amount_minor;
            $payout->update([
                'provider_payout_id' => $id,
                'status' => $reversed ? Payout::REVERSED : Payout::SENT,
                'paid_at' => $payout->paid_at ?? now(),
            ]);

            if ($reversed) {
                $this->transfers->postLedger($payout, 'transfer_restore', $payout->amount_minor);
            }

            return true;
        }, attempts: 5);
    }

    public function fail(Payout $payout): void
    {
        // Restore funds only when a pending transfer still has no provider receipt //
        DB::transaction(function () use ($payout) {
            Seller::lockForUpdate()->findOrFail($payout->seller_id);
            $payout = Payout::lockForUpdate()->findOrFail($payout->id);

            if ($payout->status === Payout::PENDING && $payout->provider_payout_id === null) {
                $payout->update(['status' => Payout::FAILED]);
                $this->transfers->postLedger($payout, 'transfer_restore', $payout->amount_minor);
            }
        }, attempts: 5);
    }
}
