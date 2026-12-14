<?php

namespace Tests\Fixtures;

use App\Models\User;
use Illuminate\Support\Facades\DB;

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
        return DB::table('offers')->insertGetId([
            'product_id' => $product,
            'seller_id' => $seller,
            'price_minor' => 1000,
            'status' => 'active',
            ...$this->catalogTimestamps(),
            ...$attributes,
        ]);
    }

    private function addKey(int $offer, array $attributes = []): void
    {
        DB::table('product_keys')->insert([
            'offer_id' => $offer,
            'encrypted_key' => 'encrypted-fixture',
            'key_fingerprint' => hash('sha256', random_bytes(16), true),
            ...$this->catalogTimestamps(),
            ...$attributes,
        ]);
    }

    private function catalogTimestamps(): array
    {
        return ['created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00'];
    }
}
