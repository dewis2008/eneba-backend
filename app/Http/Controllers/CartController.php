<?php

namespace App\Http\Controllers;

use App\Http\Requests\CartItemRequest;
use App\Http\Resources\CartResource;
use App\Services\BuyerCart;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CartController
{
    // Load the signed-in buyer's cart with current offer pricing //
    public function show(Request $request, BuyerCart $cart): CartResource
    {
        return new CartResource($cart->show($request->user()));
    }

    // Set the quantity for an offer, reusing its cart line if it already exists //
    public function store(CartItemRequest $request, BuyerCart $cart): CartResource
    {
        return new CartResource($cart->put($request->user(), $request->validated('offer_id'), $request->validated('quantity')));
    }

    // Change the quantity of a line identified within the buyer's cart //
    public function update(CartItemRequest $request, string $item, BuyerCart $cart): CartResource
    {
        return new CartResource($cart->update($request->user(), $item, $request->validated('quantity')));
    }

    public function destroy(Request $request, string $item, BuyerCart $cart): Response
    {
        $cart->remove($request->user(), $item);

        return response()->noContent();
    }
}
