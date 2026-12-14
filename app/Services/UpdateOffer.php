<?php

namespace App\Services;

use App\Enums\OfferStatus;
use App\Models\Offer;
use Illuminate\Support\Facades\DB;

class UpdateOffer
{
    public function handle(Offer $offer, array $fields): Offer
    {
        return DB::transaction(function () use ($offer, $fields): Offer {
            // Recheck the archive status after acquiring the write lock //
            $locked = Offer::query()->lockForUpdate()->findOrFail($offer->getKey());
            abort_if($locked->status === OfferStatus::Archived, 409, 'Archived offers cannot be updated.');

            $locked->update($fields);

            return $locked;
        }, attempts: 3);
    }
}
