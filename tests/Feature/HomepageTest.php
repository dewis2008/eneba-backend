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
}
