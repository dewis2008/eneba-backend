<?php

namespace App\Services;

use App\Enums\ProductKeyStatus;
use App\Models\CartItem;
use App\Models\Offer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CreateOrder
{
    public function __construct(private CheckoutQuote $quotes) {}

    public function handle(User $user, string $token, string $idempotencyKey): Order
    {
        $keyHash = hash('sha256', $idempotencyKey);
        $requestHash = hash('sha256', $token);

        return DB::transaction(function () use ($user, $token, $keyHash, $requestHash): Order {
            User::lockForUpdate()->findOrFail($user->id);
            $previous = Order::where('user_id', $user->id)->where('idempotency_key_hash', $keyHash)->first();

            if ($previous !== null) {
                abort_unless(hash_equals($previous->checkout_request_hash, $requestHash), 409, 'This idempotency key was used with a different checkout quote.');

                return $previous->load('sellerOrders.items');
            }

            $quoted = $this->quotes->read($user, $token);
            ['snapshot' => $current, 'offers' => $offers] = $this->quotes->capture($user, lock: true);
            abort_unless($quoted === $current, 409, 'The cart, price, or available stock has changed. Request a new quote.');

            $order = Order::create([
                'user_id' => $user->id,
                'status' => Order::PENDING,
                'currency' => $current['currency'],
                'total_minor' => $current['total_minor'],
                'expires_at' => now()->addMinutes(config('checkout.reservation_minutes'))->startOfSecond(),
                'idempotency_key_hash' => $keyHash,
                'checkout_request_hash' => $requestHash,
            ]);

            $groups = [];

            foreach ($current['items'] as $line) {
                $offer = $offers->get($line['offer_id']);
                $group = $groups[$offer->seller_id] ??= $order->sellerOrders()->create([
                    'seller_id' => $offer->seller_id,
                    'seller_name' => $offer->seller->display_name,
                ]);

                $quantity = $line['quantity'];
                $price = $line['unit_price_minor'];
                $item = $group->items()->create([
                    'order_id' => $order->id,
                    'offer_id' => $offer->id,
                    'seller_id' => $offer->seller_id,
                    'product_name' => $offer->product->name,
                    'platform' => $offer->product->platform,
                    'region' => $offer->product->region,
                    'edition' => $offer->product->edition,
                    'quantity' => $quantity,
                    'unit_price_minor' => $price,
                    'discount_minor' => 0,
                    'tax_minor' => 0,
                    'buyer_fee_minor' => 0,
                    'commission_minor' => 0,
                    'seller_proceeds_minor' => $quantity * $price,
                ]);

                $this->reserve($offer, $item, $order);
            }

            CartItem::whereKey(array_column($current['items'], 'cart_item_id'))->delete();

            return $order->load('sellerOrders.items');
        }, attempts: 5);
    }

    private function reserve(Offer $offer, OrderItem $item, Order $order): void
    {
        $ids = $offer->keys()->available()->orderBy('id')->limit($item->quantity)->lockForUpdate()->pluck('id');
        abort_unless($ids->count() === $item->quantity, 409, 'An offer has insufficient stock.');

        $offer->keys()->whereKey($ids->all())->update([
            'status' => ProductKeyStatus::Reserved,
            'order_item_id' => $item->id,
            'reserved_until' => $order->expires_at,
        ]);
    }
}
