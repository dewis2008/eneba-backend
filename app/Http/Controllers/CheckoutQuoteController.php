<?php

namespace App\Http\Controllers;

use App\Services\CheckoutQuote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutQuoteController
{
    public function store(Request $request, CheckoutQuote $quote): JsonResponse
    {
        return response()->json(['data' => $quote->issue($request->user())]);
    }
}
