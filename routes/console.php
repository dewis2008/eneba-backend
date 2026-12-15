<?php

use App\Jobs\CloseStripeCheckoutSessions;
use App\Jobs\ReconcileStalledProviderOperations;
use App\Jobs\ReleaseExpiredReservations;
use App\Models\Order;
use App\Services\FulfillOrder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('orders:fulfill-confirmed', function (FulfillOrder $fulfillment): void {
    Order::where('status', Order::CONFIRMED)->select('id')->eachById(fn (Order $order) => $fulfillment->handle($order->id));
})->purpose('Deliver keys for previously confirmed buyer orders');

Schedule::job(new ReleaseExpiredReservations)->everyMinute();
Schedule::job(new CloseStripeCheckoutSessions)->everyMinute();
Schedule::job(new ReconcileStalledProviderOperations)->everyFiveMinutes();
