<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\CatalogController;
use App\Models\Cart;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Seller;
use App\Models\SellerOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->group(function () {
    Route::get('/', fn () => redirect()->away(Config::string('app.frontend_url')));

    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->whereNumber('id')
        ->middleware(['signed', 'throttle:6,1,verify-email'])
        ->name('verification.verify');
});

Route::prefix('api')->group(function () {
    Route::middleware('api')->group(function () {
        Route::get('/products', [CatalogController::class, 'index']);
        Route::get('/products/{slug}', [CatalogController::class, 'show']);
        Route::get('/products/{slug}/offers', [CatalogController::class, 'offers']);
    });

    Route::middleware('web')->group(function () {
        Route::middleware('guest:web')->group(function () {
            Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:6,1,register')->name('register');
            Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login');
        });

        Route::post('/forgot-password', [PasswordResetController::class, 'send'])->middleware('throttle:6,1,password-email')->name('password.email');
        Route::post('/reset-password', [PasswordResetController::class, 'store'])->middleware('throttle:6,1,password-update')->name('password.update');

        Route::middleware(['auth:web', 'auth.session'])->group(function () {
            Route::get('/me', [AuthenticatedSessionController::class, 'show'])->name('me');
            Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

            Route::get('/email/verify', fn () => response()->json(['message' => __('Your email address is not verified.')], 403))
                ->name('verification.notice');
            Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])
                ->middleware('throttle:3,1,resend-verification')
                ->name('verification.send');
        });
    });

    Route::middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('/user', fn (Request $request) => $request->user());

        Route::middleware('verified')->group(function () {
            Route::get('/carts/{cart}', fn (Cart $cart) => $cart)->can('view', 'cart');
            Route::get('/orders/{order}', fn (Order $order) => $order)->can('view', 'order');
            Route::get('/sellers/{seller}', fn (Seller $seller) => $seller)->can('view', 'seller');
            Route::get('/offers/{offer}', fn (Offer $offer) => $offer)->can('view', 'offer');
            Route::get('/seller-orders/{sellerOrder}', fn (SellerOrder $sellerOrder) => $sellerOrder)->can('view', 'sellerOrder');
        });
    });
});
