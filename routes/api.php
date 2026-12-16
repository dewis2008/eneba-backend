<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutQuoteController;
use App\Http\Controllers\HomepageController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderKeyController;
use App\Http\Controllers\PaymentController;
use App\Models\Cart;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

// Handle the browser redirect outside the API prefix //
Route::middleware('web')->group(function () {
    Route::get('/', fn () => redirect()->away(Config::string('app.frontend_url')));
});

Route::prefix('api')->group(function () {
    // Expose the public catalog without requiring a session //
    Route::middleware('api')->group(function () {
        Route::get('/homepage', HomepageController::class);
        Route::get('/products', [CatalogController::class, 'index']);
        Route::get('/product-filter-options', [CatalogController::class, 'filterOptions']);
        Route::get('/products/{slug}', [CatalogController::class, 'show']);
        Route::get('/products/{slug}/offers', [CatalogController::class, 'offers']);
    });

    // Use the web session for authentication //
    Route::middleware('web')->group(function () {
        Route::middleware('guest:web')->group(function () {
            Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:6,1,register')->name('register');
            Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login');
        });

        // Require a current browser session for account actions //
        Route::middleware(['auth:web', 'auth.session'])->group(function () {
            Route::get('/me', [AuthenticatedSessionController::class, 'show'])->name('me');
            Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
        });
    });

    // Authenticate marketplace requests through Sanctum //
    Route::middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('/user', fn (Request $request) => $request->user());

        Route::get('/cart', [CartController::class, 'show']);
        Route::post('/cart/items', [CartController::class, 'store']);
        Route::patch('/cart/items/{item}', [CartController::class, 'update'])->whereNumber('item');
        Route::delete('/cart/items/{item}', [CartController::class, 'destroy'])->whereNumber('item');
        Route::post('/checkout/quote', [CheckoutQuoteController::class, 'store']);
        Route::get('/orders', [OrderController::class, 'index']);
        Route::post('/orders', [OrderController::class, 'store']);
        Route::post('/orders/{order}/items/{item}/keys/{key}/reveal', [OrderKeyController::class, 'reveal'])
            ->whereNumber(['order', 'item', 'key'])->can('view', 'order');
        Route::post('/orders/{order}/payments', [PaymentController::class, 'store'])->can('view', 'order');
        Route::get('/orders/{order}/payments/{payment}', [PaymentController::class, 'show'])
            ->whereNumber('payment')->can('view', 'order');

        // Apply the resource policies to individual marketplace records //
        Route::get('/carts/{cart}', fn (Cart $cart) => $cart)->can('view', 'cart');
        Route::get('/orders/{order}', fn (Order $order) => $order)->can('view', 'order');
    });
});
