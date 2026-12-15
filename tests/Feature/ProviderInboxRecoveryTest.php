<?php

namespace Tests\Feature;

use App\Jobs\ReconcileStalledProviderOperations;
use App\Models\PaymentEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Fixtures\RecoverablePaymentRecords;
use Tests\TestCase;

class ProviderInboxRecoveryTest extends TestCase
{
    use DatabaseTruncation, RecoverablePaymentRecords;

    private const QUEUE = 'test-finance-restart';

    private const SECRET = 'whsec_restart_fixture';

    public function test_an_accepted_event_survives_worker_restart_and_can_be_traced_to_seller_earnings(): void
    {
        // Use the real database queue so an accepted event can outlive its first worker //
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        config([
            'queue.default' => 'database', 'queue.connections.database.queue' => self::QUEUE,
            'services.stripe.secret' => 'sk_test_fixture', 'services.stripe.webhook_secret' => self::SECRET,
        ]);
        $payment = $this->reservedPayment('worker-restart');
        $this->sendEvent($this->successEvent($payment, 'evt_worker_restart', 'pi_worker_restart'));

        $this->assertDatabaseHas('payment_events', ['provider_event_id' => 'evt_worker_restart', 'status' => PaymentEvent::RECEIVED]);
        $this->assertDatabaseCount('jobs', 1);
        $firstWorker = $this->process(['tests/Fixtures/reserve-provider-job.php', self::QUEUE]);
        $firstWorker->mustRun();
        $jobId = (int) trim($firstWorker->getOutput());
        $queued = DB::table('jobs')->where('id', $jobId)->first();
        $this->assertNotNull($queued->reserved_at);
        $this->assertSame(1, $queued->attempts);
        $this->assertDatabaseCount('seller_ledger_entries', 0);
        DB::table('jobs')->where('id', $jobId)->update(['reserved_at' => time() - 180]);

        $this->process(['artisan', 'queue:work', 'database', '--queue='.self::QUEUE, '--once', '--sleep=0'])->mustRun();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('payment_events', [
            'provider_event_id' => 'evt_worker_restart', 'status' => PaymentEvent::PROCESSED, 'payment_id' => $payment->id,
        ]);

        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'web')->getJson("/api/admin/financial/payments/{$payment->id}/ledger")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'sale');

        $another = $this->reservedPayment('missing-job');
        $this->sendEvent($this->successEvent($another, 'evt_missing_job', 'pi_missing_job'));
        DB::table('jobs')->where('queue', self::QUEUE)->delete();
        DB::table('payment_events')->where('provider_event_id', 'evt_missing_job')->update(['created_at' => now()->subMinutes(6)]);

        (new ReconcileStalledProviderOperations)->handle();
        $this->assertDatabaseCount('jobs', 1);
        $this->process(['artisan', 'queue:work', 'database', '--queue='.self::QUEUE, '--once', '--sleep=0'])->mustRun();
        $this->assertDatabaseHas('payment_events', [
            'provider_event_id' => 'evt_missing_job', 'status' => PaymentEvent::PROCESSED, 'payment_id' => $another->id,
        ]);
        $this->assertDatabaseCount('seller_ledger_entries', 2);
    }

    private function sendEvent(array $event): void
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);

        $this->call('POST', '/api/webhooks/stripe', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], content: $body)->assertNoContent();
    }

    private function process(array $arguments): Process
    {
        // Run the worker fixture in a separate process against the same test database //
        return new Process([PHP_BINARY, ...$arguments], base_path(), [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => DB::connection()->getDatabaseName(),
            'CACHE_STORE' => 'array',
            'DB_QUEUE' => self::QUEUE,
            'QUEUE_CONNECTION' => 'database',
        ], timeout: 15);
    }
}
