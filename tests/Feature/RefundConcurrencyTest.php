<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\RefundRecords;
use Tests\TestCase;

class RefundConcurrencyTest extends TestCase
{
    use DatabaseTruncation, RefundRecords;

    public function test_two_concurrent_refunds_cannot_reserve_more_than_the_captured_payment(): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $fixture = $this->refundableOrder();
        $admin = User::factory()->create(['is_admin' => true]);
        $workers = [];

        foreach (['refund-one', 'refund-two'] as $key) {
            $workers[] = new Process([
                PHP_BINARY, base_path('tests/Fixtures/refund-request.php'),
                (string) $admin->id, (string) $fixture['order'], (string) $fixture['item'], $key,
            ], base_path(), [
                'APP_ENV' => 'testing',
                'DB_DATABASE' => DB::connection()->getDatabaseName(),
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
            ], timeout: 15);
        }

        try {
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

        $this->assertDatabaseCount('refunds', 1);
        $this->assertDatabaseHas('refunds', ['amount_minor' => 600, 'status' => 'pending']);
    }
}
