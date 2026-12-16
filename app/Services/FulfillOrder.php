<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProductKeyStatus;
use App\Models\Order;
use App\Models\ProductKey;
use DomainException;
use Illuminate\Support\Facades\DB;

class FulfillOrder
{
    public function handle(int $orderId): void
    {
        // Use the order lock to make fulfillment safe to retry //
        DB::transaction(function () use ($orderId): void {
            $order = Order::lockForUpdate()->findOrFail($orderId);

            if ($order->status === OrderStatus::Fulfilled) {
                return;
            }

            $payment = $order->payments()->whereKey($order->confirmed_payment_id)->lockForUpdate()->first();

            if ($order->status !== OrderStatus::Confirmed || $payment?->status !== PaymentStatus::Paid || $payment->paid_at === null) {
                throw new DomainException('Only an order with a confirmed payment can be fulfilled.');
            }

            // Load the saved order lines and lock their assigned keys before changing stock //
            $items = $order->items()->get();
            $keys = ProductKey::whereIn('order_item_id', $items->modelKeys())->orderBy('id')->lockForUpdate()
                ->get(['id', 'order_item_id', 'status', 'reserved_until']);
            $counts = $keys->countBy('order_item_id');

            // Previously confirmed orders can already have sold keys with their assignments intact.
            if ($items->isEmpty() || $items->contains(fn ($item) => $counts->get($item->id) !== $item->quantity)
                || $keys->contains(fn (ProductKey $key) => $key->status !== ProductKeyStatus::Sold
                    && ($key->status !== ProductKeyStatus::Reserved
                        || $key->reserved_until === null
                        || $key->reserved_until->lte($payment->paid_at)))) {
                throw new DomainException('The paid order does not have all of its reserved keys.');
            }

            ProductKey::whereKey($keys->modelKeys())->where('status', ProductKeyStatus::Reserved)->update([
                'status' => ProductKeyStatus::Sold,
                'sold_at' => $payment->paid_at,
                'reserved_until' => null,
            ]);

            $order->update(['status' => OrderStatus::Fulfilled, 'fulfilled_at' => now()]);
        }, attempts: 5);
    }
}
