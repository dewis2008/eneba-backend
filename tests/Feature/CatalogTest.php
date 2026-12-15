<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    public function test_guests_can_search_filter_and_paginate_active_products(): void
    {
        // Mix catalog states and matching fields so filtering happens before pagination //
        $alpha = $this->createProduct('space-alpha', ['name' => 'Pilots Alpha']);
        $beta = $this->createProduct('space-beta', ['name' => 'Pilots Beta']);
        $this->createProduct('space-console', ['platform' => 'Console']);
        $this->createProduct('space-eu', ['region' => 'Europe']);
        $this->createProduct('space-deluxe', ['edition' => 'Deluxe']);
        $this->createProduct('space-archived', ['is_active' => false]);
        $this->createProduct('other');

        $url = '/api/products?q=space&platform=PC&region=Global&edition=Standard&per_page=1';

        $this->getJson($url)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $alpha)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1);
        $this->getJson($url.'&page=2')
            ->assertOk()
            ->assertJsonPath('data.0.id', $beta)
            ->assertJsonPath('meta.current_page', 2);

        $this->getJson('/api/products')->assertOk()->assertJsonPath('meta.per_page', 20);
        $this->getJson('/api/products?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson('/api/products?q=%25')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_sorting_and_price_bounds_use_the_cheapest_sellable_offer_before_pagination(): void
    {
        $alpha = $this->createProduct('alpha');
        $beta = $this->createProduct('beta');
        $gamma = $this->createProduct('gamma');
        $seller = $this->createSeller('seller');
        $inactive = $this->createSeller('inactive', ['status' => 'suspended']);
        $other = $this->createSeller('other');

        $this->addKey($this->createOffer($alpha, $seller, ['price_minor' => 1400]));
        $this->addKey($this->createOffer($alpha, $other, ['price_minor' => 1900]));
        $this->addKey($this->createOffer($alpha, $inactive, ['price_minor' => 100]));
        $this->createOffer($alpha, $other, ['price_minor' => 50]);
        $this->addKey($this->createOffer($alpha, $other, ['price_minor' => 99, 'status' => 'paused']));
        $this->addKey($this->createOffer($alpha, $seller, ['price_minor' => 400, 'currency' => 'USD']));
        $this->addKey($this->createOffer($beta, $seller, ['price_minor' => 1000]));
        $this->addKey($this->createOffer($gamma, $seller, ['price_minor' => 2200]));

        $this->getJson('/api/products?sort=price_asc&per_page=1')
            ->assertOk()->assertJsonPath('data.0.slug', 'beta')->assertJsonPath('meta.total', 3);
        $this->getJson('/api/products?sort=price_desc&per_page=1&page=2')
            ->assertOk()->assertJsonPath('data.0.slug', 'alpha')->assertJsonPath('data.0.price_minor', 1400);
        $this->getJson('/api/products?sort=name_desc')
            ->assertOk()->assertJsonPath('data.0.slug', 'gamma');
        $this->getJson('/api/products?min_price_minor=1500&max_price_minor=2400')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'gamma');
        $this->getJson('/api/products?currency=USD&max_price_minor=450')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.price_minor', 400)
            ->assertJsonPath('data.0.currency', 'USD');
        $this->getJson('/api/products?sort=unknown&min_price_minor=500&max_price_minor=100')
            ->assertUnprocessable()->assertJsonValidationErrors(['sort', 'max_price_minor']);
    }

    public function test_search_ranks_literal_matches_and_handles_missing_and_swapped_letters(): void
    {
        $this->createProduct('halo', ['name' => 'Halo']);
        $this->createProduct('hades', ['name' => 'Hades']);
        $this->createProduct('hads-deluxe', ['name' => 'Hads Deluxe']);
        $this->createProduct('hads', ['name' => 'Hads']);

        $this->getJson('/api/products?q=HADS&sort=name_desc&per_page=1')
            ->assertOk()->assertJsonPath('data.0.slug', 'hads')->assertJsonPath('meta.total', 3);
        $this->getJson('/api/products?q=hads&sort=name_desc&page=2&per_page=1')
            ->assertOk()->assertJsonPath('data.0.slug', 'hads-deluxe');
        $this->getJson('/api/products?q=hads&sort=name_desc&page=3&per_page=1')
            ->assertOk()->assertJsonPath('data.0.slug', 'hades');
        $this->createProduct('celeste', ['name' => 'Celeste']);
        $this->getJson('/api/products?q=celsete')
            ->assertOk()->assertJsonPath('data.0.slug', 'celeste')->assertJsonCount(1, 'data');
    }

    public function test_guests_can_read_active_products_and_receive_404_for_inactive_or_unknown_slugs(): void
    {
        // Set up public and hidden product slugs for unauthenticated reads //
        $product = $this->createProduct('active-game');
        $this->createProduct('inactive-game', ['is_active' => false]);

        $this->getJson('/api/products/active-game')->assertOk()->assertJsonPath('data.id', $product);
        $this->getJson('/api/products/active-game/offers')->assertOk()->assertExactJsonStructure([
            'data', 'links', 'meta',
        ])->assertJsonCount(0, 'data');

        foreach (['inactive-game', 'missing-game'] as $slug) {
            $this->getJson("/api/products/{$slug}")->assertNotFound();
            $this->getJson("/api/products/{$slug}/offers")->assertNotFound();
            $this->getJson("/api/products/{$slug}/offers?per_page=101")->assertNotFound();
        }
    }

    // Cover SQL wildcard characters with literal catalog search terms //
    public function test_product_search_matches_literal_percent_signs_and_underscores(): void
    {
        // Seed wildcard lookalikes so escaped search can be distinguished from SQL pattern matching //
        $product = $this->createProduct('space_game', ['name' => '100% Orange!']);
        $this->createProduct('space-game', ['name' => '100X Orange!']);

        foreach (['100% orange!', 'space_game'] as $term) {
            $this->getJson('/api/products?q='.rawurlencode($term))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $product);
        }
    }

    public function test_public_offers_include_multiple_sellers_and_exclude_unavailable_offers(): void
    {
        // Contrast stocked active sellers with offers that should be filtered out //
        $product = $this->createProduct('game');
        $north = $this->createSeller('north', ['display_name' => 'North Shop']);
        $south = $this->createSeller('south');
        $inactiveSeller = $this->createSeller('suspended', ['status' => 'suspended']);
        $northOffer = $this->createOffer($product, $north, ['price_minor' => 1100]);
        $southOffer = $this->createOffer($product, $south, ['price_minor' => 1200]);

        foreach ([
            $northOffer,
            $southOffer,
            $this->createOffer($product, $inactiveSeller),
            $this->createOffer($product, $north, ['status' => 'draft']),
            $this->createOffer($product, $north, ['status' => 'archived']),
        ] as $offer) {
            $this->addKey($offer);
        }

        $this->createOffer($product, $north);
        $reservedOffer = $this->createOffer($product, $south);
        $this->addKey($reservedOffer, ['status' => 'reserved']);
        $assignedOffer = $this->createOffer($product, $south);
        $history = $this->createOrderHistory($assignedOffer, $south, User::factory()->create());
        $this->addKey($assignedOffer, ['order_item_id' => $history['item'], 'status' => 'available']);

        $this->getJson('/api/products/game/offers')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0', [
                'id' => $northOffer,
                'price_minor' => 1100,
                'currency' => 'EUR',
                'seller' => ['id' => $north, 'display_name' => 'North Shop', 'slug' => 'north'],
            ])
            ->assertJsonPath('data.1.id', $southOffer)
            ->assertJsonPath('data.1.seller.id', $south);

        $this->getJson('/api/products/game/offers?per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $southOffer);

        $this->getJson('/api/products/game/offers?q=Shop&seller=north&currency=EUR&min_price_minor=1100&max_price_minor=1100')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $northOffer);
        $this->getJson('/api/products/game/offers?currency=USD')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/products/game/offers?currency=EUR&min_price_minor=1200&max_price_minor=1100')
            ->assertUnprocessable()->assertJsonValidationErrors('max_price_minor');
    }

    public function test_offer_search_matches_literal_characters_in_seller_names(): void
    {
        // Use seller names with literal wildcard characters in otherwise similar offers //
        $product = $this->createProduct('game');
        $seller = $this->createSeller('north', ['display_name' => '50% Off']);
        $otherSeller = $this->createSeller('south', ['display_name' => '50X Off']);
        $offer = $this->createOffer($product, $seller);
        $this->addKey($offer);
        $this->addKey($this->createOffer($product, $otherSeller));

        $this->getJson('/api/products/game/offers?q=50%25')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $offer);
    }

    public function test_price_bounds_require_currency_and_filter_only_that_currency(): void
    {
        // Compare offers in different currencies so numeric bounds cannot cross currencies //
        $product = $this->createProduct('game');
        $seller = $this->createSeller('north');
        $euroOffer = $this->createOffer($product, $seller, ['price_minor' => 900]);
        $this->addKey($euroOffer);
        $this->addKey($this->createOffer($product, $seller, ['price_minor' => 900, 'currency' => 'JPY']));
        $this->addKey($this->createOffer($product, $seller, ['price_minor' => 1100]));

        $listing = '/api/products/game/offers';
        $this->getJson($listing)->assertOk()->assertJsonCount(3, 'data');

        foreach (['min_price_minor=0', 'max_price_minor=1000'] as $bound) {
            $this->getJson($listing.'?'.$bound)
                ->assertUnprocessable()->assertJsonValidationErrors('currency');
        }

        $this->getJson($listing.'?currency=EUR&max_price_minor=1000')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $euroOffer);
    }
}
