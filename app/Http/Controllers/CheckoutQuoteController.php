<?php

namespace App\Http\Controllers;

use App\Services\CheckoutQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutQuoteController
{
    // Quote the buyer's current cart before any product keys are reserved //
    public function store(Request $request, CheckoutQuote $quote): JsonResponse
    {
        return response()->json(['data' => $quote->issue($request->user())]);
    }
}
