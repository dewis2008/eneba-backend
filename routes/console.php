<?php

use App\Jobs\CloseStripeCheckoutSessions;
use App\Jobs\ReleaseExpiredReservations;
use App\Models\Order;
use App\Services\FulfillOrder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('orders:fulfill-confirmed', function (FulfillOrder $fulfillment): void {
    Order::where('status', Order::CONFIRMED)->select('id')->eachById(fn (Order $order) => $fulfillment->handle($order->id));
})->purpose('Fulfill previously confirmed orders and post their sales');

Schedule::job(new ReleaseExpiredReservations)->everyMinute();

Schedule::job(new CloseStripeCheckoutSessions)->everyMinute();
