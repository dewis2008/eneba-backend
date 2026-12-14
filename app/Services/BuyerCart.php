<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\Offer;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;

class BuyerCart
{
    public const MAX_ITEMS = 50;

    public function show(User $user): Cart
    {
        $cart = Cart::where('user_id', $user->id)->first() ?? new Cart;

        return $cart->load('items.offer');
    }

    public function put(User $user, int $offerId, int $quantity): Cart
    {
        return $this->change($user, function () use ($user, $offerId, $quantity): void {
            Offer::sellable()->findOrFail($offerId);
            $cart = Cart::firstOrCreate(['user_id' => $user->id]);
            $item = $cart->items()->firstOrNew(['offer_id' => $offerId]);

            abort_if(! $item->exists && $cart->items()->count() >= self::MAX_ITEMS, 409, 'The cart has too many items.');

            $item->quantity = $quantity;
            $item->save();
        });
    }

    public function update(User $user, string $itemId, int $quantity): Cart
    {
        return $this->change($user, function () use ($user, $itemId, $quantity): void {
            $cart = Cart::where('user_id', $user->id)->firstOrFail();
            $cart->items()->findOrFail($itemId)->update(['quantity' => $quantity]);
        });
    }

    public function remove(User $user, string $itemId): void
    {
        $this->change($user, function () use ($user, $itemId): void {
            $cart = Cart::where('user_id', $user->id)->firstOrFail();
            $cart->items()->findOrFail($itemId)->delete();
        });
    }

    private function change(User $user, Closure $change): Cart
    {
        return DB::transaction(function () use ($user, $change): Cart {
            User::lockForUpdate()->findOrFail($user->id);
            $change();

            return $this->show($user);
        }, attempts: 3);
    }
}
