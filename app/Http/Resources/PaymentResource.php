<?php

namespace App\Http\Resources;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Hide the Checkout URL when the order no longer accepts payment //
        $open = $this->order->canAcceptPayment();
        $status = ! $open && in_array($this->status, [PaymentStatus::Pending, PaymentStatus::Ready], true)
            ? PaymentStatus::Expired : $this->status;

        return [
            ...$this->only(['id', 'order_id', 'provider', 'amount_minor', 'currency']),
            'status' => $status->value,
            'checkout_url' => $open && in_array($status, [PaymentStatus::Ready, PaymentStatus::Failed], true) ? $this->checkout_url : null,
            'paid_at' => $this->paid_at?->toISOString(),
        ];
    }
}
