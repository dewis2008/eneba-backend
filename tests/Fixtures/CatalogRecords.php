<?php

namespace Tests\Fixtures;

use App\Models\User;
use Illuminate\Support\Facades\DB;

// Build catalog fixtures directly so API tests can start from specific stored states //
trait CatalogRecords
{
    private function createProduct(string $slug, array $attributes = []): int
    {
        return DB::table('products')->insertGetId([
            'slug' => $slug,
            'name' => $slug,
            'platform' => 'PC',
            'region' => 'Global',
            'edition' => 'Standard',
            ...$this->catalogTimestamps(),
            ...$attributes,
        ]);
    }

    private function createSeller(string $slug, array $attributes = []): int
    {
        return DB::table('sellers')->insertGetId([
            'owner_user_id' => $attributes['owner_user_id'] ?? User::factory()->create()->id,
            'slug' => $slug,
            'display_name' => $slug,
            'status' => 'active',
            ...$this->catalogTimestamps(),
            ...$attributes,
        ]);
    }

    private function createOffer(int $product, int $seller, array $attributes = []): int
    {
        // Persist a known seller and product pairing without going through the management API //
        return DB::table('offers')->insertGetId([
            'product_id' => $product,
            'seller_id' => $seller,
            'price_minor' => 1000,
            'status' => 'active',
            ...$this->catalogTimestamps(),
            ...$attributes,
        ]);
    }

    private function addKey(int $offer, array $attributes = []): int
    {
        return DB::table('product_keys')->insertGetId([
            'offer_id' => $offer,
            // Use a placeholder where the scenario only needs stock to exist //
            'encrypted_key' => 'encrypted-fixture',
            'key_fingerprint' => hash('sha256', random_bytes(16), true),
            ...$this->catalogTimestamps(),
            ...$attributes,
        ]);
    }

    private function createOrderHistory(int $offer, int $seller, User $buyer): array
    {
        // Save a fulfilled order snapshot that later catalog changes cannot rewrite //
        $timestamps = $this->catalogTimestamps();

        $order = DB::table('orders')->insertGetId([
            'user_id' => $buyer->id,
            'status' => 'fulfilled',
            'total_minor' => 1000,
            'expires_at' => '2026-01-01 10:15:00',
            ...$timestamps,
        ]);

        $sellerOrder = DB::table('seller_orders')->insertGetId([
            'order_id' => $order,
            'seller_id' => $seller,
            // Use a historical value independent of the current seller name //
            'seller_name' => 'Original Shop',
            ...$timestamps,
        ]);

        $item = DB::table('order_items')->insertGetId([
            'order_id' => $order,
            'seller_order_id' => $sellerOrder,
            'seller_id' => $seller,
            'offer_id' => $offer,
            'product_name' => 'Original Game',
            'platform' => 'PC',
            'region' => 'Global',
            'edition' => 'Standard',
            'quantity' => 1,
            'unit_price_minor' => 1000,
            'discount_minor' => 0,
            'tax_minor' => 0,
            'buyer_fee_minor' => 0,
            'commission_minor' => 100,
            'seller_proceeds_minor' => 900,
            ...$timestamps,
        ]);

        return ['order' => $order, 'seller_order' => $sellerOrder, 'item' => $item];
    }

    private function catalogTimestamps(): array
    {
        return ['created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00'];
    }
}
