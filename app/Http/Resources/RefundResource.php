<?php

namespace App\Http\Resources;

use App\Models\Refund;
use App\Models\RefundItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Refund */
class RefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Return the saved line allocations so the administrator can trace the refund //
        return [
            ...$this->only(['id', 'order_id', 'payment_id', 'amount_minor', 'reason']),
            'kind' => $this->stripe_payment_capture_id === null ? 'order_items' : 'unused_capture',
            'currency' => $this->currency(),
            'status' => $this->status->value,
            'refunded_at' => $this->refunded_at?->toISOString(),
            'items' => $this->items->sortBy('id')->values()->map(fn (RefundItem $item) => $item->only([
                'order_item_id', 'merchandise_minor', 'tax_minor', 'buyer_fee_minor', 'seller_debit_minor', 'commission_reversal_minor',
            ])),
        ];
    }
}
