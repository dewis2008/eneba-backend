<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MarketplaceDatabaseConstraintsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DATETIME = '2026-01-01 10:00:00';

    public function test_fresh_schema_keeps_the_payment_link_without_retired_provider_and_account_tables(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'confirmed_payment_id'));
        $this->assertFalse(Schema::hasColumn('payments', 'checkout_session_id'));
        $this->assertFalse(Schema::hasColumn('payments', 'provider_recovery_status'));
        $this->assertFalse(Schema::hasColumn('users', 'email_verified_at'));
        $this->assertFalse(Schema::hasTable('payment_events'));
        $this->assertFalse(Schema::hasTable('stripe_payment_captures'));
        $this->assertFalse(Schema::hasTable('password_reset_tokens'));
    }

    public function test_database_rejects_a_second_cart_for_the_same_user(): void
    {
        // Bypass the HTTP layer to exercise the database uniqueness constraint directly //
        $cart = [
            'user_id' => User::factory()->create()->id,
            ...$this->timestamps(),
        ];
        DB::table('carts')->insert($cart);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->expectExceptionMessage('carts_user_id_unique');

        DB::table('carts')->insert($cart);
    }

    public function test_database_rejects_an_order_item_for_another_sellers_offer(): void
    {
        // Build a line with a valid offer belonging to a different seller //
        $sellerId = $this->createSeller('first-seller');
        $otherSellerId = $this->createSeller('second-seller');
        $orderId = $this->createOrder();
        $sellerOrderId = $this->createSellerOrder($orderId, $sellerId);
        $productId = $this->createProduct();
        $ownOfferId = $this->createOffer($sellerId, $productId);
        $otherOfferId = $this->createOffer($otherSellerId, $productId);
        $item = $this->orderItem($orderId, $sellerOrderId, $sellerId, $ownOfferId);
        DB::table('order_items')->insert($item);

        $this->expectForeignKeyViolation('order_items_offer_seller_fk');

        DB::table('order_items')->insert([...$item, 'offer_id' => $otherOfferId]);
    }

    public function test_database_rejects_assigning_a_key_to_an_order_item_for_a_different_offer(): void
    {
        // Use two legitimate offers to exercise the composite assignment constraint //
        $sellerId = $this->createSeller('seller');
        $orderId = $this->createOrder();
        $sellerOrderId = $this->createSellerOrder($orderId, $sellerId);
        $productId = $this->createProduct();
        $orderedOfferId = $this->createOffer($sellerId, $productId);
        $otherOfferId = $this->createOffer($sellerId, $productId);
        $itemId = DB::table('order_items')->insertGetId($this->orderItem($orderId, $sellerOrderId, $sellerId, $orderedOfferId));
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

    // Assert the exact foreign key so another database error cannot satisfy the test //
    private function expectForeignKeyViolation(string $constraint): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');
        $this->expectExceptionMessage($constraint);
    }

    private function createSeller(string $slug): int
    {
        return DB::table('sellers')->insertGetId([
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

    private function createOrder(): int
    {
        return DB::table('orders')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'total_minor' => 1000,
            'expires_at' => '2026-01-01 10:15:00',
            ...$this->timestamps(),
        ]);
    }

    private function createSellerOrder(int $orderId, int $sellerId): int
    {
        return DB::table('seller_orders')->insertGetId([
            'order_id' => $orderId,
            'seller_id' => $sellerId,
            'seller_name' => 'Test Seller',
            ...$this->timestamps(),
        ]);
    }

    private function orderItem(int $orderId, int $sellerOrderId, int $sellerId, int $offerId): array
    {
        return [
            'seller_order_id' => $sellerOrderId,
            'order_id' => $orderId,
            'offer_id' => $offerId,
            'seller_id' => $sellerId,
            'product_name' => 'Test Game',
            'platform' => 'PC',
            'region' => 'Global',
            'edition' => 'Standard',
            'quantity' => 1,
            'unit_price_minor' => 1000,
            ...$this->timestamps(),
        ];
    }

    private function timestamps(): array
    {
        return ['created_at' => self::DATETIME, 'updated_at' => self::DATETIME];
    }
}
