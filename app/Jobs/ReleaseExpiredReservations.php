<?php

namespace App\Jobs;

use App\Enums\OrderStatus;
use App\Enums\ProductKeyStatus;
use App\Models\Order;
use App\Models\ProductKey;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ReleaseExpiredReservations implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function handle(): void
    {
        // Use the same expiration cutoff for every batch //
        $cutoff = now();

        Order::where('status', OrderStatus::Pending)->where('expires_at', '<=', $cutoff)
            ->select('id')->chunkById(100, function ($orders) use ($cutoff): void {
                foreach ($orders as $candidate) {
                    DB::transaction(function () use ($candidate, $cutoff): void {
                        $order = Order::lockForUpdate()->find($candidate->id);

                        // Recheck eligibility after locking because the order may have changed //
                        if ($order === null || $order->status !== OrderStatus::Pending || $order->expires_at->isAfter($cutoff)) {
                            return;
                        }

                        // Return keys that are still reserved while expiring the order in the same transaction //
                        ProductKey::whereIn('order_item_id', $order->items()->select('id'))
                            ->where('status', ProductKeyStatus::Reserved)
                            ->update([
                                'status' => ProductKeyStatus::Available,
                                'order_item_id' => null,
                                'reserved_until' => null,
                            ]);

                        $order->update(['status' => OrderStatus::Expired]);
                    }, attempts: 3);
                }
            });
    }
}
