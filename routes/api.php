<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CheckoutQuoteController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderKeyController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\StripeWebhookController;
use App\Models\Cart;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

// Handle browser redirects and signed email links outside the API prefix //
Route::middleware('web')->group(function () {
    Route::get('/', fn () => redirect()->away(Config::string('app.frontend_url')));

    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->whereNumber('id')
        ->middleware(['signed', 'throttle:6,1,verify-email'])
        ->name('verification.verify');
});

Route::prefix('api')->group(function () {
    Route::post('/webhooks/stripe', [StripeWebhookController::class, 'store']);

    // Expose the public catalog without requiring a session //
    Route::middleware('api')->group(function () {
        Route::get('/products', [CatalogController::class, 'index']);
        Route::get('/products/{slug}', [CatalogController::class, 'show']);
        Route::get('/products/{slug}/offers', [CatalogController::class, 'offers']);
    });

    // Use the web session for authentication and account recovery //
    Route::middleware('web')->group(function () {
        Route::middleware('guest:web')->group(function () {
            Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:6,1,register')->name('register');
            Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login');
        });

        Route::post('/forgot-password', [PasswordResetController::class, 'send'])->middleware('throttle:6,1,password-email')->name('password.email');
        Route::post('/reset-password', [PasswordResetController::class, 'store'])->middleware('throttle:6,1,password-update')->name('password.update');

        // Require a current browser session for account and verification actions //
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

    // Authenticate marketplace requests through Sanctum //
    Route::middleware(['api', 'auth:sanctum'])->group(function () {
        Route::get('/user', fn (Request $request) => $request->user());

        Route::middleware('verified')->group(function () {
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
});
