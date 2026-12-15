<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class CheckoutConcurrencyTest extends TestCase
{
    use CatalogRecords, DatabaseTruncation;

    public function test_only_one_of_two_checkouts_can_reserve_the_last_key(): void
    {
        // Use independent workers to contend for the single available key //
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());

        $product = $this->createProduct('last-key');
        $offer = $this->createOffer($product, $this->createSeller('shop'));
        $this->addKey($offer);
        $workers = [];

        foreach (User::factory()->count(2)->create() as $buyer) {
            Auth::forgetGuards();
            $this->actingAs($buyer, 'web');
            $this->postJson('/api/cart/items', ['offer_id' => $offer, 'quantity' => 1])->assertOk();
            $quote = $this->postJson('/api/checkout/quote')->assertOk()
                ->assertJsonPath('data.items.0.available_stock', 1)->json('data.quote_token');

            $workers[] = new Process(
                [PHP_BINARY, base_path('tests/Fixtures/checkout-request.php'), (string) $buyer->id, $quote],
                base_path(),
                [
                    'APP_ENV' => 'testing',
                    'DB_DATABASE' => DB::connection()->getDatabaseName(),
                    'CACHE_STORE' => 'array',
                    'SESSION_DRIVER' => 'array',
                ],
                timeout: 15,
            );
        }

        try {
            // Hold the shared product lock until both independent requests reach it.
            DB::beginTransaction();

            try {
                Product::lockForUpdate()->findOrFail($product);

                foreach ($workers as $worker) {
                    $worker->start();
                }

                foreach ($workers as $worker) {
                    $ready = $worker->waitUntil(fn ($type, $output) => str_contains($output, "product-lock\n"));
                    $this->assertTrue($ready, $worker->getOutput().$worker->getErrorOutput());
                }
            } finally {
                DB::rollBack();
            }

            $statuses = [];

            foreach ($workers as $worker) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                $this->assertSame(1, preg_match('/^status (\d+)$/m', $worker->getOutput(), $matches));
                $statuses[] = (int) $matches[1];
            }

            sort($statuses);
            $this->assertSame([201, 409], $statuses);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('seller_orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseCount('cart_items', 1);
        $this->assertDatabaseHas('product_keys', [
            'offer_id' => $offer,
            'status' => 'reserved',
            'order_item_id' => DB::table('order_items')->sole()->id,
        ]);
    }
}
