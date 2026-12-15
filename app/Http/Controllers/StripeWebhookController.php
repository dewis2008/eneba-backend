<?php

namespace App\Http\Controllers;

use App\Services\StripeWebhookInbox;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StripeWebhookController
{
    public function store(Request $request, StripeWebhookInbox $inbox): Response
    {
        // Pass the raw request body through so Stripe's signature can be verified //
        $inbox->receive($request->getContent(), $request->header('Stripe-Signature', ''));

        return response()->noContent();
    }
}
