<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class OrderDeliveryTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    public function test_buyer_history_and_seller_lists_are_scoped_and_exclude_key_material(): void
    {
        // Set up delivered orders for multiple accounts to test both history views //
        $buyer = User::factory()->create();
        $owner = User::factory()->create();
        $seller = $this->createSeller('west', ['owner_user_id' => $owner->id]);
        $otherSeller = $this->createSeller('east');
        $own = $this->deliveredOrder($buyer, $seller, 'own-game');
        $newest = $this->deliveredOrder($buyer, $otherSeller, 'newest-game');
        $other = $this->deliveredOrder(User::factory()->create(), $otherSeller, 'foreign-game');

        $this->getJson('/api/orders')->assertUnauthorized();

        $this->signInAs($buyer);
        $history = $this->getJson('/api/orders?per_page=1')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $newest['order'])
            ->assertJsonPath('data.0.seller_orders.0.items.0.keys.0.id', $newest['key'])
            ->assertJsonPath('meta.total', 2)
            ->assertJsonMissingPath('data.0.seller_orders.0.items.0.keys.0.key')
            ->assertJsonMissingPath('data.0.seller_orders.0.items.0.keys.0.encrypted_key')
            ->assertDontSee('DELIVERED-GAME-KEY');
        $this->assertNotContains($other['order'], array_column($history->json('data'), 'id'));
        $this->getJson('/api/orders?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $own['order']);

        $this->signInAs($owner);
        $this->getJson("/api/sellers/{$seller}/orders")
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $own['seller_order'])
            ->assertJsonPath('data.0.items.0.seller_proceeds_minor', 900)
            ->assertJsonMissingPath('data.0.items.0.keys')
            ->assertJsonMissingPath('data.0.user_id');
        $this->getJson("/api/sellers/{$otherSeller}/orders")->assertNotFound();
    }

    public function test_only_the_order_owner_can_reveal_and_the_response_is_not_cacheable(): void
    {
        // Use a fulfilled order with a real encrypted key to exercise reveal authorization and caching //
        $this->freezeTime();
        $buyer = User::factory()->create();
        $sellerOwner = User::factory()->create();
        $seller = $this->createSeller('west', ['owner_user_id' => $sellerOwner->id]);
        $own = $this->deliveredOrder($buyer, $seller, 'own-game');
        $url = $this->revealUrl($own['order'], $own['item'], $own['key']);

        $this->postJson($url)->assertUnauthorized();

        foreach ([$sellerOwner, User::factory()->create(['is_admin' => true]), User::factory()->create()] as $other) {
            $this->signInAs($other);
            $this->postJson($url)->assertNotFound()->assertDontSee('DELIVERED-GAME-KEY');
        }

        $this->assertDatabaseHas('product_keys', ['id' => $own['key'], 'revealed_at' => null]);

        $this->signInAs($buyer);
        $response = $this->postJson($url)->assertOk()
            ->assertJsonPath('data.key', 'DELIVERED-GAME-KEY');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertDatabaseHas('product_keys', ['id' => $own['key'], 'revealed_at' => now()->toDateTimeString()]);

        $this->travel(1)->minute();
        $this->postJson($url)->assertOk()->assertExactJson($response->json());
    }

    public function test_reveal_checks_order_item_and_key_membership_and_requires_fulfillment(): void
    {
        // Pair mismatched resources and change fulfillment state to check the reveal boundaries //
        $buyer = User::factory()->create();
        $seller = $this->createSeller('west');
        $first = $this->deliveredOrder($buyer, $seller, 'first-game');
        $second = $this->deliveredOrder($buyer, $seller, 'second-game');

        $this->signInAs($buyer);
        $this->postJson($this->revealUrl($first['order'], $second['item'], $second['key']))->assertNotFound();
        $this->postJson($this->revealUrl($first['order'], $first['item'], $second['key']))->assertNotFound();

        $url = $this->revealUrl($first['order'], $first['item'], $first['key']);
        DB::table('orders')->where('id', $first['order'])->update(['status' => Order::CONFIRMED]);
        $this->postJson($url)->assertConflict();
        $this->getJson('/api/orders?page=2&per_page=1')->assertOk()
            ->assertJsonMissingPath('data.0.seller_orders.0.items.0.keys');

        DB::table('orders')->where('id', $first['order'])->update(['status' => Order::FULFILLED]);
        DB::table('product_keys')->where('id', $first['key'])->update(['status' => 'reserved']);
        $this->postJson($url)->assertConflict();

        $this->assertDatabaseHas('product_keys', ['id' => $first['key'], 'revealed_at' => null]);
        $this->assertDatabaseHas('product_keys', ['id' => $second['key'], 'revealed_at' => null]);
    }

    private function deliveredOrder(User $buyer, int $seller, string $slug): array
    {
        // Seed a fulfilled order and return the IDs needed for a key reveal //
        $offer = $this->createOffer($this->createProduct($slug), $seller);
        $history = $this->createOrderHistory($offer, $seller, $buyer);
        $key = $this->addKey($offer, [
            'order_item_id' => $history['item'],
            'status' => 'sold',
            'encrypted_key' => Crypt::encryptString('DELIVERED-GAME-KEY'),
        ]);

        return [...$history, 'key' => $key];
    }

    private function signInAs(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function revealUrl(int $order, int $item, int $key): string
    {
        return "/api/orders/{$order}/items/{$item}/keys/{$key}/reveal";
    }
}
