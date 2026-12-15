<?php

namespace App\Services;

use App\Enums\SellerStatus;
use App\Jobs\SubmitStripeTransfer;
use App\Models\Payout;
use App\Models\Seller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SellerTransfers
{
    public function __construct(private OnboardStripeSeller $onboarding) {}

    public function balances(Seller $seller): array
    {
        // Sum only ledger entries that are available, grouped by currency //
        return DB::table('seller_ledger_entries')
            ->where('seller_id', $seller->id)
            ->where('available_at', '<=', now())
            ->selectRaw('currency, SUM(amount_minor) AS available_minor')
            ->groupBy('currency')->orderBy('currency')->get()
            ->map(fn ($row) => ['currency' => $row->currency, 'available_minor' => (int) $row->available_minor])
            ->all();
    }

    public function request(Seller $seller, int $amount, string $currency): Payout
    {
        // Check that the seller and connected account can transfer funds before claiming the balance //
        abort_unless($seller->status === SellerStatus::Active && ! $seller->transfersPaused(), 409, 'Seller transfers are paused.');
        $account = $this->onboarding->status($seller);
        abort_unless($account['transfers_enabled'], 409, 'Complete Stripe Connect onboarding before requesting a transfer.');

        return DB::transaction(function () use ($seller, $amount, $currency, $account): Payout {
            $seller = Seller::lockForUpdate()->findOrFail($seller->id);
            abort_unless($seller->status === SellerStatus::Active && ! $seller->transfersPaused()
                && $seller->payout_provider === Payout::PROVIDER
                && $seller->provider_account_id === $account['account_id'], 409, 'Seller transfers are paused.');

            // Recheck the balance under the seller lock to serialize concurrent requests //
            $available = DB::table('seller_ledger_entries')->where('seller_id', $seller->id)->where('currency', $currency)
                ->where('available_at', '<=', now())->lockForUpdate()->sum('amount_minor');
            abort_if($available < $amount, 409, 'Insufficient available seller balance.');

            $payout = Payout::create([
                'seller_id' => $seller->id,
                'provider' => Payout::PROVIDER,
                'provider_account_id' => $account['account_id'],
                'request_key' => (string) Str::uuid(),
                'status' => Payout::PENDING,
                'amount_minor' => $amount,
                'currency' => $currency,
            ]);
            $this->postLedger($payout, 'transfer', -$amount);
            SubmitStripeTransfer::dispatch($payout->id)->afterCommit();

            return $payout;
        }, attempts: 5);
    }

    public function postLedger(Payout $payout, string $kind, int $amount): void
    {
        // Tie each debit or restoration to a stable source for the payout //
        DB::table('seller_ledger_entries')->insert([
            'seller_id' => $payout->seller_id,
            'payout_id' => $payout->id,
            'kind' => $kind,
            'amount_minor' => $amount,
            'currency' => $payout->currency,
            'source_key' => "{$kind}:payout:{$payout->id}",
            'available_at' => now(),
            'created_at' => now(),
        ]);
    }
}
