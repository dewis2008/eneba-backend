<?php

namespace Tests\Feature;

use App\Jobs\ProcessStripeWebhook;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\RefundRecords;
use Tests\TestCase;

class FinancialAdministrationTest extends TestCase
{
    use LazilyRefreshDatabase, RefundRecords;

    private const API = '/api/admin/financial';

    public function test_a_verified_admin_can_trace_only_the_confirmed_payment_to_order_ledger_entries(): void
    {
        // Use multiple attempts on the same order to isolate the confirming payment's ledger //
        $fixture = $this->refundableOrder();
        $payment = $fixture['payment'];
        $group = $payment->order->sellerOrders()->sole();
        $ledgerId = DB::table('seller_ledger_entries')->insertGetId([
            'seller_id' => $group->seller_id, 'seller_order_id' => $group->id, 'kind' => 'sale',
            'amount_minor' => 900, 'currency' => 'EUR', 'source_key' => 'sale:fixture',
            'available_at' => now(), 'created_at' => now(),
        ]);
        $anotherPayment = Payment::forceCreate([
            'order_id' => $payment->order_id, 'provider' => Payment::STRIPE, 'request_key' => (string) Str::uuid(),
            'status' => 'pending', 'amount_minor' => 1000, 'currency' => 'EUR',
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->getJson(self::API.'/payments')->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'web')->getJson(self::API.'/payments')->assertForbidden();
        Auth::forgetGuards();
        $this->actingAs(User::factory()->unverified()->create(['is_admin' => true]), 'web')
            ->getJson(self::API.'/payments')->assertForbidden();
        Auth::forgetGuards();
        $this->actingAs($admin, 'web')->getJson(self::API."/payments/{$payment->id}")->assertOk()
            ->assertJsonPath('data.order_id', $payment->order_id)->assertJsonMissingPath('data.request_key')
            ->assertJsonMissingPath('data.checkout_url');
        $this->getJson(self::API."/payments/{$payment->id}/ledger")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ledgerId)->assertJsonPath('data.0.seller_id', $group->seller_id);
        $this->getJson(self::API."/payments/{$anotherPayment->id}/ledger")->assertOk()->assertJsonCount(0, 'data');

        foreach (['refunds', 'disputes', 'transfers', 'events', 'captures'] as $record) {
            $this->getJson(self::API."/$record")->assertOk()->assertJsonStructure(['data', 'links', 'meta']);
        }

        $this->getJson(self::API.'/anything')->assertNotFound();
        $this->getJson(self::API.'/audits')->assertOk()->assertJsonFragment([
            'actor_user_id' => $admin->id, 'action' => 'view_ledger', 'record_type' => 'payments', 'record_id' => $payment->id,
        ]);
    }

    public function test_replay_is_audited_and_uses_the_stored_event_without_exposing_its_payload(): void
    {
        // Store a provider event and verify replay reads it without returning the encrypted inbox data //
        Queue::fake([ProcessStripeWebhook::class]);
        $event = PaymentEvent::create([
            'provider' => Payment::STRIPE, 'provider_account_ref' => 'platform', 'provider_event_id' => 'evt_replay',
            'event_type' => 'test.unknown', 'status' => PaymentEvent::IGNORED, 'processed_at' => now(),
            'payload' => ['data' => ['object' => ['private_data' => 'secret']]],
        ]);
        $admin = User::factory()->create(['is_admin' => true]);
        $url = self::API."/events/{$event->id}";

        $this->actingAs(User::factory()->create(), 'web')->postJson($url.'/replay')->assertForbidden();
        Auth::forgetGuards();
        $this->actingAs($admin, 'web')->getJson($url)->assertOk()
            ->assertJsonPath('data.provider_event_id', $event->provider_event_id)->assertJsonMissingPath('data.payload');
        $this->postJson($url.'/replay')->assertAccepted()->assertJsonPath('data.event_id', $event->id);

        $this->assertSame(PaymentEvent::RECEIVED, $event->refresh()->status);
        $this->assertNull($event->processed_at);
        $this->assertDatabaseHas('financial_audits', [
            'actor_user_id' => $admin->id, 'action' => 'replay', 'record_type' => 'events', 'record_id' => $event->id,
        ]);
        Queue::assertPushed(ProcessStripeWebhook::class, fn ($job) => $job->eventId === $event->id);
        app()->call([new ProcessStripeWebhook($event->id), 'handle']);
        $this->assertSame(PaymentEvent::IGNORED, $event->fresh()->status);
    }
}
