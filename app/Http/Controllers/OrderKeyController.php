<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\RevealOrderKey;
use Illuminate\Http\JsonResponse;

class OrderKeyController
{
    public function reveal(Order $order, string $item, string $key, RevealOrderKey $reveal): JsonResponse
    {
        return response()->json(['data' => $reveal->handle($order, $item, $key)])
            ->header('Cache-Control', 'no-store, private');
    }
}
