<?php

namespace App\Services;

use App\Enums\OfferStatus;
use App\Enums\SellerStatus;
use App\Models\Cart;
use App\Models\Offer;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use JsonException;

class CheckoutQuote
{
    public function issue(User $user): array
    {
        ['snapshot' => $snapshot, 'offers' => $offers] = $this->capture($user);
        $expiresAt = now()->addMinutes(config('checkout.quote_minutes'));

        // Bind the snapshot to its buyer, checkout purpose, and expiration in the encrypted token //
        return [
            ...$snapshot,
            'items' => array_map(fn (array $line) => [
                ...$line,
                'product_name' => $offers->get($line['offer_id'])->product->name,
            ], $snapshot['items']),
            'expires_at' => $expiresAt->toISOString(),
            'quote_token' => Crypt::encryptString(json_encode([
                'purpose' => 'checkout.quote',
                'buyer' => $user->id,
                'expires_at' => $expiresAt->timestamp,
                'snapshot' => $snapshot,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    public function read(User $user, string $token): array
    {
        try {
            $quote = json_decode(Crypt::decryptString($token), associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            abort(422, 'The checkout quote is invalid.');
        }

        // Accept this token only for checkout by the buyer who requested it //
        abort_unless(
            ($quote['purpose'] ?? null) === 'checkout.quote' && ($quote['buyer'] ?? null) === $user->id,
            422,
            'The checkout quote is invalid.',
        );
        abort_if($quote['expires_at'] <= now()->timestamp, 409, 'The checkout quote has expired.');

        return $quote['snapshot'];
    }

    public function capture(User $user, bool $lock = false): array
    {
        $cart = Cart::where('user_id', $user->id)->first();

        // Keep a stable line order so checkout can compare snapshots directly //
        $items = $cart?->items()->orderBy('offer_id')->get();

        abort_if($items === null || $items->isEmpty(), 409, 'The cart is empty.');
        abort_if($items->count() > BuyerCart::MAX_ITEMS, 409, 'The cart has too many items.');

        // Read the current offer and stock snapshot for every line in the cart //
        $offers = $this->offers($items->pluck('offer_id')->all(), $lock);
        $lines = [];
        $currency = $offers->first()->currency;
        $total = 0;

        foreach ($items as $item) {
            $offer = $offers->get($item->offer_id);
            $this->checkOffer($offer, $currency);

            // Count available stock under a lock when capturing for order creation //
            $quantity = $item->quantity;
            $stock = $offer->keys()->available()->when($lock, fn ($keys) => $keys->lockForUpdate())->count();
            abort_if($quantity > $stock, 409, 'An offer has insufficient stock.');

            // Validate the unit price and check for overflow before multiplying and adding //
            $price = filter_var($offer->price_minor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            abort_if($price === false || $price > intdiv(PHP_INT_MAX - $total, $quantity), 409, 'The cart total is too large.');

            $total += $price * $quantity;
            $lines[] = [
                'cart_item_id' => $item->id,
                'offer_id' => $offer->id,
                'quantity' => $quantity,
                'unit_price_minor' => $price,
                'available_stock' => $stock,
            ];
        }

        return [
            'snapshot' => ['currency' => $currency, 'total_minor' => $total, 'items' => $lines],
            'offers' => $offers,
        ];
    }

    private function offers(array $ids, bool $lock): Collection
    {
        $query = Offer::whereKey($ids)->orderBy('id');

        if (! $lock) {
            return $query->with(['product', 'seller'])->get()->keyBy('id');
        }

        // Lock catalog rows in the same order for concurrent checkouts.
        $products = Product::whereKey((clone $query)->pluck('product_id')->unique()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $offers = $query->lockForUpdate()->get()->keyBy('id');
        $sellers = Seller::whereKey($offers->pluck('seller_id')->unique()->all())
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($offers as $offer) {
            $offer->setRelation('product', $products->get($offer->product_id));
            $offer->setRelation('seller', $sellers->get($offer->seller_id));
        }

        return $offers;
    }

    private function checkOffer(Offer $offer, string $currency): void
    {
        abort_unless(
            $offer->status === OfferStatus::Active && $offer->product->is_active && $offer->seller->status === SellerStatus::Active,
            409,
            'An offer is no longer sellable.',
        );
        abort_unless($offer->currency === $currency, 409, 'All items in an order must use the same currency.');
    }
}
