<?php

namespace App\Services;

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

            if ($order->status === Order::FULFILLED) {
                return;
            }

            $payment = $order->payments()->whereKey($order->confirmed_payment_id)->lockForUpdate()->first();

            if ($order->status !== Order::CONFIRMED || $payment?->status !== PaymentStatus::Paid || $payment->paid_at === null) {
                throw new DomainException('Only an order with a confirmed payment can be fulfilled.');
            }

            // Load the saved order lines and lock their assigned keys before changing stock //
            $groups = $order->sellerOrders()->with('items')->get();
            $items = $groups->flatMap(fn ($group) => $group->items);
            $keys = ProductKey::whereIn('order_item_id', $items->pluck('id'))->orderBy('id')->lockForUpdate()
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

            // Use one fulfillment timestamp for stock, seller sales, and the final order state //
            $now = now();
            $sales = [];

            foreach ($groups as $group) {
                $amount = 0;

                foreach ($group->items as $item) {
                    $proceeds = filter_var($item->seller_proceeds_minor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

                    if ($proceeds === false || $proceeds > PHP_INT_MAX - $amount) {
                        throw new DomainException('Seller proceeds exceed the ledger amount range.');
                    }

                    $amount += $proceeds;
                }

                if ($amount > 0) {
                    $sales[] = [
                        'seller_id' => $group->seller_id,
                        'seller_order_id' => $group->id,
                        'kind' => 'sale',
                        'source_key' => 'sale:seller_order:'.$group->id,
                        'amount_minor' => $amount,
                        'currency' => $order->currency,
                        'available_at' => $now,
                        'created_at' => $now,
                    ];
                }
            }

            ProductKey::whereKey($keys->modelKeys())->where('status', ProductKeyStatus::Reserved)->update([
                'status' => ProductKeyStatus::Sold,
                'sold_at' => $payment->paid_at,
                'reserved_until' => null,
            ]);

            // Post only nonzero seller proceeds before completing fulfillment //
            if ($sales !== []) {
                DB::table('seller_ledger_entries')->insert($sales);
            }

            $order->update(['status' => Order::FULFILLED, 'fulfilled_at' => $now]);
        }, attempts: 5);
    }
}
