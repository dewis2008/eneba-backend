<?php

namespace App\Http\Resources;

use App\Models\Payout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payout */
class SellerTransferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Flag unresolved pending submissions once automatic retries have stopped //
        return [
            'id' => $this->id,
            'status' => $this->status,
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'stripe_transfer_id' => $this->provider_payout_id,
            'created_at' => $this->created_at,
            'requires_reconciliation' => $this->status === Payout::PENDING
                && $this->submission_started_at?->lte(now()->subHours(Payout::RETRY_HOURS)) === true,
        ];
    }
}
