<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class CatalogManagementTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    public function test_administrators_can_create_edit_view_and_filter_products_and_sellers(): void
    {
        // Use a verified administrator for catalog writes and status filters //
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        $newOwner = User::factory()->create();
        $this->signInAs($admin);

        $createdProduct = $this->postJson('/api/admin/products', [
            'name' => 'Space Game',
            'slug' => 'space-game',
            'platform' => 'PC',
            'region' => 'Global',
            'edition' => 'Standard',
        ])->assertCreated()->assertJsonPath('data.is_active', true);

        $product = $createdProduct->json('data.id');
        $this->patchJson("/api/admin/products/{$product}", ['name' => 'Space Game Remastered'])
            ->assertOk()->assertJsonPath('data.name', 'Space Game Remastered');
        $this->getJson("/api/admin/products/{$product}")
            ->assertOk()->assertJsonPath('data.slug', 'space-game');
        $this->getJson('/api/admin/products?q=Remastered&status=active&per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $product)->assertJsonPath('meta.per_page', 1);
        $this->getJson('/api/admin/products?status=archived')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/products?status=pending')->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson('/api/admin/products/0', ['name' => []])->assertNotFound();

        $this->postJson('/api/admin/sellers', [
            'owner_user_id' => true,
            'display_name' => 'New Shop',
            'slug' => 'new-shop',
        ])->assertUnprocessable()->assertJsonPath('errors.owner_user_id.0', 'The owner user id field must be an integer.');

        $seller = $this->postJson('/api/admin/sellers', [
            'owner_user_id' => (string) $owner->id,
            'display_name' => 'New Shop',
            'slug' => 'new-shop',
        ])->assertCreated()
            ->assertJsonPath('data.owner_user_id', $owner->id)
            ->assertJsonPath('data.status', 'pending')
            ->json('data.id');

        $this->patchJson("/api/admin/sellers/{$seller}", [
            'display_name' => 'Space Shop',
            'slug' => 'new-shop',
            'status' => 'active',
        ])->assertOk()->assertJsonPath('data.status', 'active');
        $this->getJson("/api/admin/sellers/{$seller}")
            ->assertOk()->assertJsonPath('data.owner_user_id', $owner->id);
        $this->getJson('/api/admin/sellers?q=space&status=active&per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $seller)->assertJsonPath('meta.total', 1);

        $this->patchJson("/api/admin/sellers/{$seller}", ['owner_user_id' => $newOwner->id])
            ->assertUnprocessable()->assertJsonValidationErrors('owner_user_id');
        $this->patchJson("/api/admin/sellers/{$seller}", ['status' => 'archived'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->patchJson('/api/admin/sellers/0', ['status' => 'archived'])->assertNotFound();
        $this->assertDatabaseHas('sellers', ['id' => $seller, 'owner_user_id' => $owner->id, 'status' => 'active']);
        $this->assertDatabaseHas('products', ['id' => $product, 'name' => 'Space Game Remastered']);
    }

    public function test_guests_receive_401_and_buyers_seller_owners_and_unverified_admins_receive_403(): void
    {
        // Exercise the same administrative actions across accounts with different permissions //
        $sellerOwner = User::factory()->create();
        $seller = $this->createSeller('west', ['owner_user_id' => $sellerOwner->id]);
        $buyer = User::factory()->create();
        $unverifiedAdmin = User::factory()->unverified()->create(['is_admin' => true]);
        $product = $this->createProduct('game');

        $this->getJson('/api/admin/products')->assertUnauthorized();
        $this->postJson("/api/sellers/{$seller}/offers", [])->assertUnauthorized();

        // Verify that authorization wins even for nonexistent admin update targets //
        foreach ([$buyer, $sellerOwner, $unverifiedAdmin] as $user) {
            $this->signInAs($user);
            $this->getJson('/api/admin/sellers')->assertForbidden();
            $this->patchJson("/api/admin/sellers/{$seller}", ['status' => 'suspended'])->assertForbidden();
            $this->patchJson('/api/admin/sellers/0', ['status' => 'archived'])->assertForbidden();
            $this->deleteJson("/api/admin/products/{$product}")->assertForbidden();
            $this->patchJson('/api/admin/products/0', [])->assertForbidden();
        }

        $this->assertDatabaseHas('sellers', ['id' => $seller, 'status' => 'active']);
        $this->assertDatabaseHas('products', ['id' => $product, 'is_active' => true]);
    }

    public function test_owners_can_create_and_filter_offers_and_receive_422_for_ownership_changes(): void
    {
        // Create a seller-owned offer and verify the owner and product cannot be reassigned //
        $owner = User::factory()->create();
        $seller = $this->createSeller('east', ['owner_user_id' => $owner->id]);
        $otherSeller = $this->createSeller('west');
        $product = $this->createProduct('star-game');
        $otherProduct = $this->createProduct('other-game');
        $this->createOffer($otherProduct, $seller);
        $this->createOffer($product, $otherSeller);
        $this->signInAs($owner);

        $collection = "/api/sellers/{$seller}/offers";
        $offer = $this->postJson($collection, ['product_id' => (string) $product, 'price_minor' => '1250'])
            ->assertCreated()
            ->assertJsonPath('data.seller_id', $seller)
            ->assertJsonPath('data.product_id', $product)
            ->assertJsonPath('data.price_minor', 1250)
            ->assertJsonPath('data.status', 'draft')
            ->json('data.id');

        $this->patchJson("/api/offers/{$offer}", ['status' => 'active', 'price_minor' => '1500'])
            ->assertOk()->assertJsonPath('data.price_minor', 1500)->assertJsonPath('data.status', 'active');
        $this->getJson($collection."?q=star&product_id={$product}&status=active&per_page=1")
            ->assertOk()->assertJsonPath('data.0.id', $offer)->assertJsonPath('meta.total', 1);

        $this->postJson($collection, ['seller_id' => $otherSeller, 'product_id' => $product, 'price_minor' => 1500])
            ->assertUnprocessable()->assertJsonValidationErrors('seller_id');
        $this->patchJson("/api/offers/{$offer}", ['seller_id' => $otherSeller, 'product_id' => $otherProduct])
            ->assertUnprocessable()->assertJsonValidationErrors(['seller_id', 'product_id']);
        $this->patchJson("/api/offers/{$offer}", ['status' => 'archived'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('offers', [
            'id' => $offer, 'seller_id' => $seller, 'product_id' => $product, 'price_minor' => 1500, 'status' => 'active',
        ]);
    }

    public function test_offer_writes_reject_booleans_in_integer_fields(): void
    {
        // Send JSON booleans in numeric fields to check strict input handling //
        $owner = User::factory()->create();
        $seller = $this->createSeller('west', ['owner_user_id' => $owner->id]);
        $product = $this->createProduct('game');
        $offer = $this->createOffer($product, $seller, ['price_minor' => 1000]);
        $this->signInAs($owner);

        $this->postJson("/api/sellers/{$seller}/offers", ['product_id' => true, 'price_minor' => true])
            ->assertUnprocessable()
            ->assertJsonPath('errors.product_id.0', 'The product id field must be an integer.')
            ->assertJsonPath('errors.price_minor.0', 'The price minor field must be an integer.');
        $this->patchJson("/api/offers/{$offer}", ['price_minor' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('price_minor');

        $this->assertDatabaseCount('offers', 1);
        $this->assertDatabaseHas('offers', ['id' => $offer, 'price_minor' => 1000]);
    }

    public function test_buyers_other_seller_owners_and_nonowner_administrators_receive_404_for_offers_management(): void
    {
        // Try offer management as accounts that do not own the seller //
        $seller = $this->createSeller('west');
        $product = $this->createProduct('game');
        $offer = $this->createOffer($product, $seller);
        $buyer = User::factory()->create();
        $otherOwner = User::factory()->create();
        $this->createSeller('east', ['owner_user_id' => $otherOwner->id]);
        $admin = User::factory()->create(['is_admin' => true]);

        foreach ([$buyer, $otherOwner, $admin] as $user) {
            $this->signInAs($user);
            $this->getJson("/api/sellers/{$seller}/offers")->assertNotFound();
            $this->postJson("/api/sellers/{$seller}/offers", ['product_id' => $product, 'price_minor' => 1000])->assertNotFound();
            $this->patchJson("/api/offers/{$offer}", ['price_minor' => 500])->assertNotFound();
            $this->deleteJson("/api/offers/{$offer}")->assertNotFound();
        }

        $this->getJson("/api/offers/{$offer}")->assertOk();
        $this->assertDatabaseHas('offers', ['id' => $offer, 'status' => 'active', 'price_minor' => 1000]);
        $this->assertDatabaseCount('offers', 1);
    }

    public function test_archiving_hides_listings_and_preserves_order_history(): void
    {
        // Create an order snapshot before archiving so historical reads can be checked //
        $admin = User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        $buyer = User::factory()->create();
        $product = $this->createProduct('game', ['name' => 'Renamed Game']);
        $seller = $this->createSeller('west', ['owner_user_id' => $owner->id, 'display_name' => 'Renamed Shop']);
        $offer = $this->createOffer($product, $seller);
        $history = $this->createOrderHistory($offer, $seller, $buyer);
        $this->addKey($offer);
        // Compare public visibility before and after each archive operation //
        $listing = '/api/products/game/offers';

        $this->getJson($listing)->assertOk()->assertJsonPath('data.0.id', $offer);
        $this->signInAs($admin);

        $this->deleteJson("/api/admin/products/{$product}")->assertNoContent();
        $this->deleteJson("/api/admin/products/{$product}")->assertNoContent();
        $this->getJson($listing)->assertNotFound();
        $this->getJson('/api/admin/products?status=archived')->assertOk()->assertJsonPath('data.0.id', $product);
        $this->patchJson("/api/admin/products/{$product}", ['is_active' => true])->assertOk();

        $this->deleteJson("/api/admin/sellers/{$seller}")->assertNoContent();
        $this->deleteJson("/api/admin/sellers/{$seller}")->assertNoContent();
        $this->getJson($listing)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/sellers?status=archived')->assertOk()->assertJsonPath('data.0.id', $seller);
        $this->patchJson("/api/admin/sellers/{$seller}", ['status' => 'active'])->assertOk();
        $this->getJson($listing)->assertOk()->assertJsonPath('data.0.id', $offer);

        $this->signInAs($owner);
        $this->deleteJson("/api/offers/{$offer}")->assertNoContent();
        $this->deleteJson("/api/offers/{$offer}")->assertNoContent();
        $this->patchJson("/api/offers/{$offer}", ['status' => 'active'])->assertConflict();
        $this->patchJson("/api/offers/{$offer}", ['price_minor' => true])
            ->assertConflict()->assertJsonPath('message', 'Archived offers cannot be updated.');
        $this->getJson($listing)->assertOk()->assertJsonCount(0, 'data');

        $this->getJson('/api/seller-orders/'.$history['seller_order'])
            ->assertOk()->assertJsonPath('seller_name', 'Original Shop');
        $this->signInAs($buyer);
        $this->getJson('/api/orders/'.$history['order'])->assertOk()->assertJsonPath('total_minor', 1000);

        $this->assertDatabaseHas('offers', [
            'id' => $offer, 'product_id' => $product, 'seller_id' => $seller, 'status' => 'archived',
        ]);
        $this->assertDatabaseHas('order_items', [
            'id' => $history['item'],
            'order_id' => $history['order'],
            'seller_order_id' => $history['seller_order'],
            'offer_id' => $offer,
            'seller_id' => $seller,
            'product_name' => 'Original Game',
            'unit_price_minor' => 1000,
        ]);
    }

    private function signInAs(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }
}
