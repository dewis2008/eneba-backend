<?php

namespace Tests\Feature;

use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\SellerTransferRecords;
use Tests\TestCase;

class SellerTransferConcurrencyTest extends TestCase
{
    use DatabaseTruncation, SellerTransferRecords;

    public function test_two_concurrent_requests_cannot_overdraw_the_seller_balance(): void
    {
        // Submit two competing transfers against the same available balance //
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $owner = User::factory()->create();
        $seller = $this->connectedSeller($owner, 'concurrent');
        $workers = [];

        for ($i = 0; $i < 2; $i++) {
            $workers[] = new Process([
                PHP_BINARY, base_path('tests/Fixtures/transfer-request.php'), (string) $owner->id, (string) $seller->id,
            ], base_path(), [
                'APP_ENV' => 'testing',
                'DB_DATABASE' => DB::connection()->getDatabaseName(),
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
            ], timeout: 15);
        }

        try {
            // Hold the seller row until both subprocesses reach the same balance check //
            DB::beginTransaction();

            try {
                Seller::lockForUpdate()->findOrFail($seller->id);

                foreach ($workers as $worker) {
                    $worker->start();
                }

                foreach ($workers as $worker) {
                    $ready = $worker->waitUntil(fn ($type, $output) => str_contains($output, "seller-lock\n"));
                    $this->assertTrue($ready, $worker->getOutput().$worker->getErrorOutput());
                    $this->assertStringNotContainsString('status ', $worker->getOutput());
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

        $this->assertDatabaseCount('payouts', 1);
        $this->assertDatabaseHas('seller_ledger_entries', ['seller_id' => $seller->id, 'kind' => 'transfer', 'amount_minor' => -700]);
        $this->assertSame(300, (int) DB::table('seller_ledger_entries')->where('seller_id', $seller->id)->sum('amount_minor'));
    }
}
