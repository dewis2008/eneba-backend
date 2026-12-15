<?php

namespace Tests\Fixtures;

use App\Models\Seller;
use App\Models\User;
use Illuminate\Support\Facades\DB;

trait SellerTransferRecords
{
    use CatalogRecords;

    private function connectedSeller(User $owner, string $slug, int $balance = 1000): Seller
    {
        $seller = Seller::findOrFail($this->createSeller($slug, [
            'owner_user_id' => $owner->id, 'payout_provider' => 'stripe', 'provider_account_id' => 'acct_'.$slug,
        ]));

        // Seed available proceeds directly so transfer tests can focus on the payout path //
        DB::table('seller_ledger_entries')->insert([
            'seller_id' => $seller->id,
            'kind' => 'sale',
            'amount_minor' => $balance,
            'currency' => 'EUR',
            'source_key' => 'sale:fixture:'.$seller->id,
            'available_at' => now(),
            'created_at' => now(),
        ]);

        return $seller;
    }
}
