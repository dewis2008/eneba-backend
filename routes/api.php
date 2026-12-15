<?php

use App\Http\Controllers\Admin\FinancialController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\RefundController;
use App\Http\Controllers\Admin\SellerController;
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
use App\Http\Controllers\ProductKeyController;
use App\Http\Controllers\SellerConnectController;
use App\Http\Controllers\SellerOfferController;
use App\Http\Controllers\SellerOrdersController;
use App\Http\Controllers\SellerTransferController;
use App\Http\Controllers\StripeWebhookController;
use App\Models\Cart;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Seller;
use App\Models\SellerOrder;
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
            // Require a verified administrator for catalog management //
            Route::prefix('admin')
                ->middleware('can:manage-catalog')
                ->where(['product' => '[0-9]+', 'seller' => '[0-9]+'])
                ->group(function () {
                    Route::apiResource('products', ProductController::class)->except('update');
                    Route::patch('/products/{product}', [ProductController::class, 'update']);

                    Route::apiResource('sellers', SellerController::class)->except('update');
                    Route::patch('/sellers/{seller}', [SellerController::class, 'update']);
                });

            Route::prefix('admin/financial')->middleware('can:manage-finances')->group(function () {
                Route::get('/payments/{payment}/ledger', [FinancialController::class, 'ledger'])->whereNumber('payment');
                Route::post('/events/{event}/replay', [FinancialController::class, 'replay'])->whereNumber('event');
                Route::get('/{record}', [FinancialController::class, 'index']);
                Route::get('/{record}/{id}', [FinancialController::class, 'show'])->whereNumber('id');
            });

            // Authorize seller offer management against the seller or the offer //
            Route::get('/sellers/{seller}/offers', [SellerOfferController::class, 'index'])->can('manageOffers', 'seller');
            Route::post('/sellers/{seller}/offers', [SellerOfferController::class, 'store'])->can('manageOffers', 'seller');
            Route::patch('/offers/{offer}', [SellerOfferController::class, 'update'])->can('manageOffers', 'offer');
            Route::delete('/offers/{offer}', [SellerOfferController::class, 'destroy'])->can('manageOffers', 'offer');

            // Scope inventory routes to the offer being managed //
            Route::prefix('/offers/{offer}/keys')->can('manageOffers', 'offer')->group(function () {
                Route::get('/', [ProductKeyController::class, 'index']);
                Route::post('/', [ProductKeyController::class, 'store']);
                Route::post('/import', [ProductKeyController::class, 'import']);
                Route::delete('/{key}', [ProductKeyController::class, 'destroy'])->whereNumber('key');
            });

            Route::get('/cart', [CartController::class, 'show']);
            Route::post('/cart/items', [CartController::class, 'store']);
            Route::patch('/cart/items/{item}', [CartController::class, 'update'])->whereNumber('item');
            Route::delete('/cart/items/{item}', [CartController::class, 'destroy'])->whereNumber('item');
            Route::post('/checkout/quote', [CheckoutQuoteController::class, 'store']);
            Route::post('/admin/orders/{order}/refunds', [RefundController::class, 'store'])->whereNumber('order')->can('refund', 'order');
            Route::get('/admin/orders/{order}/refunds/{refund}', [RefundController::class, 'show'])
                ->whereNumber(['order', 'refund'])->can('refund', 'order');
            Route::get('/orders', [OrderController::class, 'index']);
            Route::post('/orders', [OrderController::class, 'store']);
            Route::post('/orders/{order}/items/{item}/keys/{key}/reveal', [OrderKeyController::class, 'reveal'])
                ->whereNumber(['order', 'item', 'key'])->can('revealKey', 'order');
            Route::prefix('/sellers/{seller}/connect')->where(['seller' => '[0-9]+'])->can('manageTransfers', 'seller')->group(function () {
                Route::get('/', [SellerConnectController::class, 'show']);
                Route::post('/onboarding', [SellerConnectController::class, 'store'])->middleware('throttle:10,1,connect-onboarding');
            });
            Route::prefix('/sellers/{seller}')->where(['seller' => '[0-9]+'])->can('manageTransfers', 'seller')->group(function () {
                Route::get('/balance', [SellerTransferController::class, 'balance']);
                Route::get('/transfers', [SellerTransferController::class, 'index']);
                Route::post('/transfers', [SellerTransferController::class, 'store']);
                Route::get('/transfers/{transfer}', [SellerTransferController::class, 'show'])->whereNumber('transfer');
            });
            Route::get('/sellers/{seller}/orders', [SellerOrdersController::class, 'index'])
                ->whereNumber('seller')->can('listOrders', 'seller');
            Route::post('/orders/{order}/payments', [PaymentController::class, 'store'])->can('pay', 'order');
            Route::get('/orders/{order}/payments/{payment}', [PaymentController::class, 'show'])
                ->whereNumber('payment')->can('pay', 'order');

            // Apply the resource policies to individual marketplace records //
            Route::get('/carts/{cart}', fn (Cart $cart) => $cart)->can('view', 'cart');
            Route::get('/orders/{order}', fn (Order $order) => $order)->can('view', 'order');
            Route::get('/sellers/{seller}', fn (Seller $seller) => $seller->loadExists('activeTransferHolds as transfers_paused'))->can('view', 'seller');
            Route::get('/offers/{offer}', fn (Offer $offer) => $offer)->can('view', 'offer');
            Route::get('/seller-orders/{sellerOrder}', fn (SellerOrder $sellerOrder) => $sellerOrder)->can('view', 'sellerOrder');
        });
    });
});
