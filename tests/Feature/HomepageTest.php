<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class HomepageTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    public function test_public_homepage_returns_ordered_blocks_with_active_products_in_editorial_order(): void
    {
        $first = $this->createProduct('first');
        $this->createProduct('second');
        $this->createProduct('hidden', ['is_active' => false]);
        $offer = $this->createOffer($first, $this->createSeller('featured-seller'), ['price_minor' => 2499]);
        $this->addKey($offer);

        DB::table('homepage_blocks')->insert([
            ['slug' => 'deals', 'title' => 'Deals', 'description' => 'Current deals', 'position' => 2, 'product_slugs' => '["first"]'],
            ['slug' => 'featured', 'title' => 'Featured', 'description' => 'Editor picks', 'position' => 1, 'product_slugs' => '["second","hidden","missing","first"]'],
        ]);

        $this->getJson('/api/homepage')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', 'featured')
            ->assertJsonPath('data.0.title', 'Featured')
            ->assertJsonPath('data.0.description', 'Editor picks')
            ->assertJsonCount(2, 'data.0.products')
            ->assertJsonPath('data.0.products.0.slug', 'second')
            ->assertJsonPath('data.0.products.1.slug', 'first')
            ->assertJsonPath('data.0.products.1.price_minor', 2499)
            ->assertJsonPath('data.1.slug', 'deals');
    }

    public function test_under_ten_block_shows_all_active_products_with_sellable_eur_offers_below_ten_euros(): void
    {
        $seller = $this->createSeller('seller');
        $cheap = $this->createProduct('cheap');
        $boundary = $this->createProduct('boundary');
        $unavailable = $this->createProduct('unavailable');
        $foreign = $this->createProduct('foreign');
        $hidden = $this->createProduct('hidden', ['is_active' => false]);
        $this->addKey($this->createOffer($cheap, $seller, ['price_minor' => 999]));
        $this->addKey($this->createOffer($boundary, $seller, ['price_minor' => 1000]));
        $this->createOffer($unavailable, $seller, ['price_minor' => 100]);
        $this->addKey($this->createOffer($foreign, $seller, ['price_minor' => 100, 'currency' => 'USD']));
        $this->addKey($this->createOffer($hidden, $seller, ['price_minor' => 100]));

        DB::table('homepage_blocks')->insert([
            'slug' => 'under-ten', 'title' => 'Games under €10', 'description' => 'Deals',
            'position' => 1, 'product_slugs' => '["boundary"]',
        ]);

        $this->getJson('/api/homepage')->assertOk()
            ->assertJsonCount(1, 'data.0.products')
            ->assertJsonPath('data.0.products.0.slug', 'cheap')
            ->assertJsonPath('data.0.products.0.price_minor', 999);

        DB::table('offers')->where('product_id', $cheap)->update(['price_minor' => 1000]);
        $this->getJson('/api/homepage')->assertOk()->assertJsonCount(0, 'data.0.products');
    }
}
