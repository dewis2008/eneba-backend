<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\CatalogRecords;
use Tests\TestCase;

class SimulatedPaymentTest extends TestCase
{
    use CatalogRecords, LazilyRefreshDatabase;

    public function test_payment_is_owner_only_and_cannot_complete_without_reserved_keys(): void
    {
        $buyer = User::factory()->create();
        $seller = $this->createSeller('seller');
        $offer = $this->createOffer($this->createProduct('game'), $seller);
        $order = $this->createOrderHistory($offer, $seller, $buyer)['order'];
        DB::table('orders')->where('id', $order)->update([
            'status' => OrderStatus::Pending->value,
            'expires_at' => now()->addMinutes(15),
        ]);
        $path = "/api/orders/{$order}/payments";

        $this->postJson($path)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($path)->assertNotFound();
        $this->actingAs($buyer)->postJson($path)->assertConflict();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseHas('orders', ['id' => $order, 'status' => OrderStatus::Pending->value, 'confirmed_payment_id' => null]);

        DB::table('orders')->where('id', $order)->update(['expires_at' => now()->subMinute()]);
        $this->postJson($path)->assertConflict()->assertJsonPath('message', 'This order no longer accepts payment.');
    }

    public function test_retrying_a_historical_fulfilled_order_returns_its_original_payment(): void
    {
        $buyer = User::factory()->create();
        $seller = $this->createSeller('seller');
        $offer = $this->createOffer($this->createProduct('game'), $seller);
        $order = Order::findOrFail($this->createOrderHistory($offer, $seller, $buyer)['order']);
        $paidAt = now()->subDay()->startOfSecond();
        $payment = $order->payments()->create([
            'provider' => 'stripe',
            'request_key' => (string) Str::uuid(),
            'status' => 'paid',
            'amount_minor' => 1000,
            'currency' => 'EUR',
            'paid_at' => $paidAt,
        ]);
        $order->update(['confirmed_payment_id' => $payment->id, 'fulfilled_at' => $paidAt]);

        $this->actingAs($buyer)->postJson("/api/orders/{$order->id}/payments")->assertOk()
            ->assertJsonPath('data.id', $payment->id)->assertJsonPath('data.provider', 'stripe');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'fulfilled_at' => $paidAt]);
    }
}
