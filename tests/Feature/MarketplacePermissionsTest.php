<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MarketplacePermissionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_buyer_reads_their_cart_and_order_but_cannot_read_other_buyers_or_sellers_records(): void
    {
        // Build records for two owners to compare successful reads and hidden resources //
        $buyer = User::factory()->create();
        $owner = User::factory()->create();
        $own = $this->createMarketplaceRecords($buyer, $owner);
        $other = $this->createMarketplaceRecords(User::factory()->create(), User::factory()->create());

        $this->actingAs($buyer, 'web');

        $this->getJson('/api/carts/'.$own['carts'])->assertOk()->assertJsonPath('user_id', $buyer->id);
        $this->getJson('/api/orders/'.$own['orders'])->assertOk()->assertJsonPath('user_id', $buyer->id);
        $this->assertMarketplaceRecordsHidden($other);
        $this->getJson('/api/sellers/'.$own['sellers'])->assertNotFound();
        $this->getJson('/api/offers/'.$own['offers'])->assertNotFound();
        $this->getJson('/api/seller-orders/'.$own['seller-orders'])->assertNotFound();
    }

    public function test_a_seller_owner_reads_their_seller_records_and_their_own_purchases_only(): void
    {
        // Exercise both sides of the seller owner's account with seller and buyer records //
        $owner = User::factory()->create();
        // Give the same account separate purchase and seller records //
        $sales = $this->createMarketplaceRecords(User::factory()->create(), $owner);
        $purchases = $this->createMarketplaceRecords($owner, User::factory()->create());

        $this->actingAs($owner, 'web');

        $this->getJson('/api/me')->assertOk()->assertJsonPath('is_seller', true)->assertJsonPath('is_admin', false);
        $this->getJson('/api/sellers/'.$sales['sellers'])
            ->assertOk()
            ->assertJsonPath('owner_user_id', $owner->id)
            ->assertJsonMissingPath('provider_account_id');
        $this->getJson('/api/offers/'.$sales['offers'])->assertOk()
            ->assertJsonPath('seller_id', $sales['sellers'])->assertJsonMissingPath('seller');
        $this->getJson('/api/seller-orders/'.$sales['seller-orders'])->assertOk()
            ->assertJsonPath('seller_id', $sales['sellers'])->assertJsonMissingPath('seller');
        $this->getJson('/api/carts/'.$purchases['carts'])->assertOk();
        $this->getJson('/api/orders/'.$purchases['orders'])->assertOk();

        $this->getJson('/api/carts/'.$sales['carts'])->assertNotFound();
        $this->getJson('/api/orders/'.$sales['orders'])->assertNotFound();
        $this->getJson('/api/sellers/'.$purchases['sellers'])->assertNotFound();
        $this->getJson('/api/offers/'.$purchases['offers'])->assertNotFound();
        $this->getJson('/api/seller-orders/'.$purchases['seller-orders'])->assertNotFound();
    }

    public function test_an_administrator_can_read_marketplace_records_across_owners(): void
    {
        // Use an administrator outside both ownership scopes //
        $admin = User::factory()->create(['is_admin' => true]);
        $first = $this->createMarketplaceRecords(User::factory()->create(), User::factory()->create());
        $second = $this->createMarketplaceRecords(User::factory()->create(), User::factory()->create());

        $this->actingAs($admin, 'web');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('is_admin', true);

        foreach ([$first, $second] as $records) {
            foreach ($records as $resource => $id) {
                $this->getJson("/api/{$resource}/{$id}")->assertOk()->assertJsonPath('id', $id)
                    ->assertJsonMissingPath('seller');
            }
        }
    }

    public function test_guest_and_unverified_owners_cannot_read_marketplace_resources(): void
    {
        // Reuse owned records to verify that email verification is enforced independently of ownership //
        $user = User::factory()->unverified()->create();
        $records = $this->createMarketplaceRecords($user, $user);

        foreach ($records as $resource => $id) {
            $this->getJson("/api/{$resource}/{$id}")->assertUnauthorized();
        }

        $this->actingAs($user, 'web');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('email_verified_at', null);

        foreach ($records as $resource => $id) {
            $this->getJson("/api/{$resource}/{$id}")->assertForbidden();
            // Missing records must still be forbidden for unverified users //
            $this->getJson("/api/{$resource}/0")->assertForbidden();
        }
    }

    private function assertMarketplaceRecordsHidden(array $records): void
    {
        foreach ($records as $resource => $id) {
            $this->getJson("/api/{$resource}/{$id}")->assertNotFound();
        }
    }

    private function createMarketplaceRecords(User $buyer, User $owner): array
    {
        $timestamp = '2026-01-01 10:00:00';
        $timestamps = ['created_at' => $timestamp, 'updated_at' => $timestamp];

        $cartId = DB::table('carts')->insertGetId([
            'user_id' => $buyer->id,
            ...$timestamps,
        ]);
        $sellerId = DB::table('sellers')->insertGetId([
            'owner_user_id' => $owner->id,
            'display_name' => 'Test Seller',
            'slug' => 'seller-'.$owner->id,
            'payout_provider' => 'example',
            'provider_account_id' => 'account-'.$owner->id,
            ...$timestamps,
        ]);
        $productId = DB::table('products')->insertGetId([
            'name' => 'Test Game',
            'slug' => 'test-game-'.$sellerId,
            'platform' => 'PC',
            'region' => 'Global',
            'edition' => 'Standard',
            ...$timestamps,
        ]);
        $offerId = DB::table('offers')->insertGetId([
            'seller_id' => $sellerId,
            'product_id' => $productId,
            'price_minor' => 1000,
            ...$timestamps,
        ]);
        $orderId = DB::table('orders')->insertGetId([
            'user_id' => $buyer->id,
            'total_minor' => 1000,
            'expires_at' => '2026-01-01 10:15:00',
            ...$timestamps,
        ]);
        $sellerOrderId = DB::table('seller_orders')->insertGetId([
            'order_id' => $orderId,
            'seller_id' => $sellerId,
            'seller_name' => 'Test Seller',
            ...$timestamps,
        ]);

        return [
            'carts' => $cartId,
            'orders' => $orderId,
            'sellers' => $sellerId,
            'offers' => $offerId,
            'seller-orders' => $sellerOrderId,
        ];
    }
}
