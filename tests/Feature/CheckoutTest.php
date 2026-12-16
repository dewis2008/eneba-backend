<?php

namespace Tests\Feature;

use App\Jobs\ReleaseExpiredReservations;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    public function test_buyer_can_manage_their_cart_and_cannot_modify_another_buyers_item(): void
    {
        // Create separate buyer carts so the item scope is exercised during mutations //
        $offer = $this->createOffer($this->createProduct('game'), $this->createSeller('shop'));
        $this->addKey($offer);
        $buyer = User::factory()->create();

        $this->getJson('/api/cart')->assertUnauthorized();
        $this->actingAs($buyer, 'web')->getJson('/api/cart')->assertOk()->assertJsonPath('data.items', []);

        $item = $this->postJson('/api/cart/items', ['offer_id' => $offer, 'quantity' => 1])
            ->assertOk()
            ->assertJsonPath('data.items.0.product_name', DB::table('products')->where('slug', 'game')->value('name'))
            ->assertJsonPath('data.items.0.seller_name', DB::table('sellers')->where('slug', 'shop')->value('display_name'))
            ->assertJsonStructure(['data' => ['items' => [['product_image_url']]]])
            ->json('data.items.0.id');
        $this->postJson('/api/cart/items', ['offer_id' => $offer, 'quantity' => 2])
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.quantity', 2);
        $this->patchJson("/api/cart/items/{$item}", ['quantity' => 1])
            ->assertOk()->assertJsonPath('data.items.0.quantity', 1);

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(), 'web');
        $this->patchJson("/api/cart/items/{$item}", ['quantity' => 2])->assertNotFound();
        $this->deleteJson("/api/cart/items/{$item}")->assertNotFound();

        Auth::forgetGuards();
        $this->actingAs($buyer, 'web');
        $this->deleteJson("/api/cart/items/{$item}")->assertNoContent();
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_quote_includes_the_product_name_and_can_be_used_to_create_an_order(): void
    {
        $product = $this->createProduct('named-game', ['name' => 'Named Game']);
        $offer = $this->createOffer($product, $this->createSeller('named-shop'));
        $this->addKey($offer);
        $this->actingAs(User::factory()->create(), 'web');
        $this->postJson('/api/cart/items', ['offer_id' => $offer, 'quantity' => 1])->assertOk();

        $token = $this->postJson('/api/checkout/quote')->assertOk()
            ->assertJsonPath('data.items.0.product_name', 'Named Game')->json('data.quote_token');
        $this->postJson('/api/orders', ['quote_token' => $token], ['Idempotency-Key' => 'named-game'])
            ->assertCreated();
    }

    #[TestWith(['price'])]
    #[TestWith(['stock'])]
    public function test_orders_return_409_if_the_quote_changes_even_when_stock_is_sufficient(string $change): void
    {
        // Keep stock available while changing the quote inputs to isolate snapshot validation //
        $offer = $this->cartWithOffer();
        $quote = $this->quote();

        if ($change === 'price') {
            DB::table('offers')->where('id', $offer)->update(['price_minor' => 1100]);
        } else {
            $this->addKey($offer);
        }

        $this->postJson('/api/orders', ['quote_token' => $quote], ['Idempotency-Key' => 'stale-quote'])
            ->assertConflict();

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseMissing('product_keys', ['status' => 'reserved']);
    }

    public function test_creating_an_order_groups_sellers_reserves_each_key_and_replays_the_same_order(): void
    {
        // Use offers from distinct sellers and submit the same quote and request key twice //
        $this->freezeTime();
        $first = $this->cartWithOffer();
        $second = $this->createOffer($this->createProduct('second-game'), $this->createSeller('second-shop'), [
            'price_minor' => 1500,
        ]);
        $this->addKey($second);
        $this->addKey($second);
        $this->postJson('/api/cart/items', ['offer_id' => $second, 'quantity' => 2])->assertOk();
        $token = $this->quote();
        $anotherToken = $this->quote();

        $this->postJson('/api/orders', ['quote_token' => $token, 'idempotency_key' => 'body-only'])
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $headers = ['Idempotency-Key' => 'place-once'];
        $order = $this->postJson('/api/orders', ['quote_token' => $token], $headers)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.total_minor', 4000)
            ->assertJsonCount(2, 'data.seller_orders');
        $id = $order->json('data.id');
        $this->assertDatabaseCount('cart_items', 0);

        foreach ([$first => 1, $second => 2] as $offer => $quantity) {
            $item = DB::table('order_items')->where('order_id', $id)->where('offer_id', $offer)->sole();
            $this->assertSame($quantity, $item->quantity);
            $this->assertSame($quantity, DB::table('product_keys')->where([
                'offer_id' => $offer,
                'status' => 'reserved',
                'order_item_id' => $item->id,
                'reserved_until' => now()->addMinutes(15)->toDateTimeString(),
            ])->count());
        }

        $this->travel(11)->minutes();
        $this->postJson('/api/orders', ['quote_token' => $token], $headers)->assertCreated()->assertExactJson($order->json());
        $this->postJson('/api/orders', ['quote_token' => $anotherToken], $headers)->assertConflict();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_quotes_are_buyer_bound_and_expire(): void
    {
        // Try the quote as a different buyer and then after the validity window //
        $this->freezeTime();
        $this->cartWithOffer();
        $buyer = Auth::guard('web')->user();
        $quote = $this->quote();

        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(), 'web');
        $this->postJson('/api/orders', ['quote_token' => $quote], ['Idempotency-Key' => 'foreign'])
            ->assertUnprocessable();

        Auth::forgetGuards();
        $this->actingAs($buyer, 'web');
        $this->travel(10)->minutes();
        $this->postJson('/api/orders', ['quote_token' => $quote], ['Idempotency-Key' => 'expired'])
            ->assertConflict();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_expiry_releases_keys_and_keeps_order_history(): void
    {
        // Advance time beyond a real reservation and verify the order snapshot still exists //
        $this->freezeTime();
        $offer = $this->cartWithOffer();

        $order = $this->postJson('/api/orders', ['quote_token' => $this->quote()], ['Idempotency-Key' => 'expire'])
            ->assertCreated()->json('data.id');
        $item = DB::table('order_items')->where('order_id', $order)->value('id');

        $job = new ReleaseExpiredReservations;
        $job->handle();
        $this->assertDatabaseHas('product_keys', ['offer_id' => $offer, 'status' => 'reserved', 'order_item_id' => $item]);

        $this->travel(15)->minutes();
        $job->handle();
        $job->handle();

        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => 'expired']);
        $this->assertDatabaseHas('product_keys', [
            'offer_id' => $offer, 'status' => 'available', 'order_item_id' => null, 'reserved_until' => null,
        ]);
        $this->assertDatabaseHas('order_items', ['id' => $item, 'order_id' => $order, 'offer_id' => $offer]);
        $this->getJson('/api/products/game/offers')->assertOk()->assertJsonPath('data.0.id', $offer);
    }

    public function test_scheduler_dispatches_the_expiry_job(): void
    {
        // Fake queued execution so the scheduler dispatch can be observed directly //
        Queue::fake([ReleaseExpiredReservations::class]);

        $this->artisan('schedule:run')->assertSuccessful();

        Queue::assertPushed(ReleaseExpiredReservations::class);
    }

    private function cartWithOffer(): int
    {
        $this->actingAs(User::factory()->create(), 'web');
        $offer = $this->createOffer($this->createProduct('game'), $this->createSeller('shop'));
        $this->addKey($offer);
        $this->postJson('/api/cart/items', ['offer_id' => $offer, 'quantity' => 1])->assertOk();

        return $offer;
    }

    private function quote(): string
    {
        return $this->postJson('/api/checkout/quote')->assertOk()->json('data.quote_token');
    }
}
