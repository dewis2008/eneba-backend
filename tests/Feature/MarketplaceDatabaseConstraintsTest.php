<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarketplaceDatabaseConstraintsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DATETIME = '2026-01-01 10:00:00';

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

    #[DataProvider('refundItemOrderMismatches')]
    public function test_database_rejects_refunding_an_item_from_another_order(
        bool $useOtherOrderId,
        string $constraint,
    ): void {
        $sellerId = $this->createSeller('seller');
        $offerId = $this->createOffer($sellerId, $this->createProduct());
        $orderId = $this->createOrder();
        $otherOrderId = $this->createOrder();
        $sellerOrderId = $this->createSellerOrder($orderId, $sellerId);
        $otherSellerOrderId = $this->createSellerOrder($otherOrderId, $sellerId);
        $itemId = DB::table('order_items')->insertGetId($this->orderItem($orderId, $sellerOrderId, $sellerId, $offerId));
        $otherItemId = DB::table('order_items')->insertGetId($this->orderItem($otherOrderId, $otherSellerOrderId, $sellerId, $offerId));
        $refundId = $this->createRefund($orderId);
        $refundItem = $this->refundItem($refundId, $itemId, $orderId, $sellerId);
        DB::table('refund_items')->insert($refundItem);

        $this->expectForeignKeyViolation($constraint);

        DB::table('refund_items')->insert([
            ...$refundItem,
            'order_item_id' => $otherItemId,
            'order_id' => $useOtherOrderId ? $otherOrderId : $orderId,
        ]);
    }

    public static function refundItemOrderMismatches(): array
    {
        // Combine valid refund and item IDs from different orders //
        return [
            'matches the refund order' => [false, 'refund_items_order_item_order_seller_fk'],
            'matches the item order' => [true, 'refund_items_refund_order_fk'],
        ];
    }

    public function test_database_rejects_a_ledger_entry_for_another_sellers_refund_item(): void
    {
        // Use a refund allocation tied to another seller when posting the ledger row //
        $sellerId = $this->createSeller('seller');
        $otherSellerId = $this->createSeller('other-seller');
        $orderId = $this->createOrder();
        $sellerOrderId = $this->createSellerOrder($orderId, $sellerId);
        $offerId = $this->createOffer($sellerId, $this->createProduct());
        $itemId = DB::table('order_items')->insertGetId($this->orderItem($orderId, $sellerOrderId, $sellerId, $offerId));
        $refundId = $this->createRefund($orderId);
        $refundItemId = DB::table('refund_items')->insertGetId($this->refundItem($refundId, $itemId, $orderId, $sellerId));
        $entry = [
            'seller_id' => $sellerId,
            'refund_item_id' => $refundItemId,
            'kind' => 'refund',
            'amount_minor' => -900,
            'currency' => 'EUR',
            'source_key' => 'matching-refund',
            'available_at' => self::DATETIME,
            'created_at' => self::DATETIME,
        ];
        DB::table('seller_ledger_entries')->insert($entry);

        $this->expectForeignKeyViolation('seller_ledger_entries_refund_item_seller_fk');

        DB::table('seller_ledger_entries')->insert([
            ...$entry,
            'seller_id' => $otherSellerId,
            'source_key' => 'mismatched-refund',
        ]);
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
            'discount_minor' => 0,
            'tax_minor' => 0,
            'buyer_fee_minor' => 0,
            'commission_minor' => 100,
            'seller_proceeds_minor' => 900,
            ...$this->timestamps(),
        ];
    }

    private function createRefund(int $orderId): int
    {
        $paymentId = DB::table('payments')->insertGetId([
            'order_id' => $orderId,
            'provider' => 'test-provider',
            'request_key' => (string) Str::uuid(),
            'amount_minor' => 1000,
            'currency' => 'EUR',
            ...$this->timestamps(),
        ]);

        return DB::table('refunds')->insertGetId([
            'payment_id' => $paymentId,
            'order_id' => $orderId,
            'request_key' => (string) Str::uuid(),
            'amount_minor' => 1000,
            ...$this->timestamps(),
        ]);
    }

    private function refundItem(int $refundId, int $itemId, int $orderId, int $sellerId): array
    {
        return [
            'refund_id' => $refundId,
            'order_item_id' => $itemId,
            'order_id' => $orderId,
            'seller_id' => $sellerId,
            'merchandise_minor' => 1000,
            'tax_minor' => 0,
            'buyer_fee_minor' => 0,
            'seller_debit_minor' => 900,
            'commission_reversal_minor' => 100,
            ...$this->timestamps(),
        ];
    }

    private function timestamps(): array
    {
        return ['created_at' => self::DATETIME, 'updated_at' => self::DATETIME];
    }
}
