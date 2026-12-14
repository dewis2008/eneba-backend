<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplaceDatabaseConstraintsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DATETIME = '2026-01-01 10:00:00';

    public function test_database_rejects_a_second_cart_for_the_same_user(): void
    {
        $cart = [
            'user_id' => User::factory()->create()->id,
            ...$this->timestamps(),
        ];
        DB::table('carts')->insert($cart);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage(DB::getDriverName() === 'sqlite' ? 'carts.user_id' : 'carts_user_id_unique');

        DB::table('carts')->insert($cart);
    }

    public function test_database_rejects_an_order_item_for_another_sellers_offer(): void
    {
        $sellerId = $this->createSeller('first-seller');
        $otherSellerId = $this->createSeller('second-seller');
        $sellerOrderId = $this->createSellerOrder($sellerId);
        $productId = $this->createProduct();
        $ownOfferId = $this->createOffer($sellerId, $productId);
        $otherOfferId = $this->createOffer($otherSellerId, $productId);
        $item = $this->orderItem($sellerOrderId, $sellerId, $ownOfferId);
        DB::table('order_items')->insert($item);

        $this->expectForeignKeyViolation('order_items_offer_seller_fk');

        DB::table('order_items')->insert([...$item, 'offer_id' => $otherOfferId]);
    }

    public function test_database_rejects_assigning_a_key_to_an_order_item_for_a_different_offer(): void
    {
        $sellerId = $this->createSeller('seller');
        $sellerOrderId = $this->createSellerOrder($sellerId);
        $productId = $this->createProduct();
        $orderedOfferId = $this->createOffer($sellerId, $productId);
        $otherOfferId = $this->createOffer($sellerId, $productId);
        $itemId = DB::table('order_items')->insertGetId($this->orderItem($sellerOrderId, $sellerId, $orderedOfferId));
        $key = [
            'encrypted_key' => 'encrypted-key-fixture',
            ...$this->timestamps(),
        ];
        DB::table('product_keys')->insert([
            ...$key,
            'offer_id' => $orderedOfferId,
            'order_item_id' => $itemId,
            'key_fingerprint' => hash('sha256', 'matching-key', true),
        ]);
        $otherKeyId = DB::table('product_keys')->insertGetId([
            ...$key,
            'offer_id' => $otherOfferId,
            'key_fingerprint' => hash('sha256', 'other-key', true),
        ]);

        $this->expectForeignKeyViolation('product_keys_order_item_offer_fk');

        DB::table('product_keys')->where('id', $otherKeyId)->update(['order_item_id' => $itemId]);
    }

    private function expectForeignKeyViolation(string $constraint): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');
        $this->expectExceptionMessage(DB::getDriverName() === 'sqlite' ? 'FOREIGN KEY constraint failed' : $constraint);
    }

    private function createSeller(string $slug): int
    {
        return DB::table('sellers')->insertGetId([
            'owner_user_id' => User::factory()->create()->id,
            'display_name' => $slug,
            'slug' => $slug,
            ...$this->timestamps(),
        ]);
    }

    private function createProduct(): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'Test Game',
            'slug' => 'test-game',
            'platform' => 'PC',
            'region' => 'Global',
            'edition' => 'Standard',
            ...$this->timestamps(),
        ]);
    }

    private function createOffer(int $sellerId, int $productId): int
    {
        return DB::table('offers')->insertGetId([
            'seller_id' => $sellerId,
            'product_id' => $productId,
            'price_minor' => 1000,
            ...$this->timestamps(),
        ]);
    }

    private function createSellerOrder(int $sellerId): int
    {
        $orderId = DB::table('orders')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'total_minor' => 1000,
            'expires_at' => '2026-01-01 10:15:00',
            ...$this->timestamps(),
        ]);

        return DB::table('seller_orders')->insertGetId([
            'order_id' => $orderId,
            'seller_id' => $sellerId,
            'seller_name' => 'Test Seller',
            ...$this->timestamps(),
        ]);
    }

    private function orderItem(int $sellerOrderId, int $sellerId, int $offerId): array
    {
        return [
            'seller_order_id' => $sellerOrderId,
            'offer_id' => $offerId,
            'seller_id' => $sellerId,
            'product_name' => 'Test Game',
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
            ...$this->timestamps(),
        ];
    }

    private function timestamps(): array
    {
        return ['created_at' => self::DATETIME, 'updated_at' => self::DATETIME];
    }
}
