<?php

use App\Models\Cart;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Seller;
use App\Models\SellerOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::get('/carts/{cart}', fn (Cart $cart) => $cart)->can('view', 'cart');
    Route::get('/orders/{order}', fn (Order $order) => $order)->can('view', 'order');
    Route::get('/sellers/{seller}', fn (Seller $seller) => $seller)->can('view', 'seller');
    Route::get('/offers/{offer}', fn (Offer $offer) => $offer)->can('view', 'offer');
    Route::get('/seller-orders/{sellerOrder}', fn (SellerOrder $sellerOrder) => $sellerOrder)->can('view', 'sellerOrder');
});
