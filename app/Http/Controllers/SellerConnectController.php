<?php

namespace App\Http\Controllers;

use App\Models\Seller;
use App\Services\OnboardStripeSeller;
use Illuminate\Http\JsonResponse;

class SellerConnectController extends Controller
{
    public function show(Seller $seller, OnboardStripeSeller $onboarding): JsonResponse
    {
        // Read the connected account's current capabilities //
        return response()->json(['data' => $onboarding->status($seller)]);
    }

    public function store(Seller $seller, OnboardStripeSeller $onboarding): JsonResponse
    {
        // Keep the single-use onboarding URL out of caches //
        return response()->json(['data' => $onboarding->link($seller)])->header('Cache-Control', 'no-store');
    }
}
