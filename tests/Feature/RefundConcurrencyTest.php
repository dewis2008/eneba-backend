<?php

namespace Tests\Feature;

use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\RefundRecords;
use Tests\TestCase;

class RefundConcurrencyTest extends TestCase
{
    use DatabaseTruncation, RefundRecords;

    public function test_two_concurrent_refunds_cannot_reserve_more_than_the_captured_payment(): void
    {
        // Race two requests whose combined refund amounts exceed the capture //
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $fixture = $this->refundableOrder();
        $first = OrderItem::findOrFail($fixture['item']);
        $first->update(['unit_price_minor' => 500, 'commission_minor' => 50, 'seller_proceeds_minor' => 450]);
        $second = $first->replicate();
        $second->offer_id = $this->createOffer($this->createProduct('another-game'), $first->seller_id);
        $second->save();
        // A pre-existing payment-level refund uses capacity without reducing either line.
        Refund::create([
            'payment_id' => $fixture['payment']->id, 'order_id' => $fixture['order'], 'request_key' => (string) Str::uuid(),
            'status' => 'succeeded', 'amount_minor' => 200,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $workers = [];

        foreach (['refund-one' => $first->id, 'refund-two' => $second->id] as $key => $item) {
            $workers[] = new Process([
                PHP_BINARY, base_path('tests/Fixtures/refund-request.php'),
                (string) $admin->id, (string) $fixture['order'], (string) $item, $key,
            ], base_path(), [
                'APP_ENV' => 'testing',
                'DB_DATABASE' => DB::connection()->getDatabaseName(),
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
            ], timeout: 15);
        }

        try {
            // Hold the payment row until both refund requests are waiting to allocate the remaining capture //
            DB::beginTransaction();

            try {
                Payment::lockForUpdate()->findOrFail($fixture['payment']->id);

                foreach ($workers as $worker) {
                    $worker->start();
                }

                foreach ($workers as $worker) {
                    $ready = $worker->waitUntil(fn ($type, $output) => str_contains($output, "payment-lock\n"));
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
            $this->assertSame([202, 409], $statuses);
        } finally {
            foreach ($workers as $worker) {
                $worker->stop();
            }
        }

        $this->assertDatabaseCount('refunds', 2);
        $this->assertDatabaseHas('refunds', ['amount_minor' => 450, 'status' => 'pending']);
    }
}
