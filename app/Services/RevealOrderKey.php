<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\ProductKeyStatus;
use App\Models\Order;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class RevealOrderKey
{
    public function handle(Order $order, string $itemId, string $keyId): array
    {
        // Resolve the sold key through the order and its line before exposing plaintext //
        return DB::transaction(function () use ($order, $itemId, $keyId): array {
            $order = Order::lockForUpdate()->findOrFail($order->id);
            $item = $order->items()->findOrFail($itemId);
            $key = $item->keys()->lockForUpdate()->findOrFail($keyId);

            abort_unless(
                $order->status === OrderStatus::Fulfilled && $key->status === ProductKeyStatus::Sold,
                409,
                'This key is not ready to reveal.',
            );

            $plaintext = Crypt::decryptString($key->encrypted_key);

            if ($key->revealed_at === null) {
                $key->revealed_at = now()->startOfSecond();
                $key->save();
            }

            return [
                'key' => $plaintext,
                'revealed_at' => $key->revealed_at->toISOString(),
            ];
        }, attempts: 3);
    }
}
