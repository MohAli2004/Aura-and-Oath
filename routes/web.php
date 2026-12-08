<?php

use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LinkHubController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\Auth\EmailConfirmationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\WhishPaymentController;
use App\Http\Controllers\WishlistController;
use Illuminate\Support\Facades\Route;

Route::post('/locale', LocaleController::class)->name('locale.update');
Route::get('/lang/{locale}', LocaleController::class)->name('locale.switch');

Route::get('/sitemap.xml', SitemapController::class)
    ->name('sitemap')
    ->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Session\Middleware\AuthenticateSession::class,
        \App\Http\Middleware\SetStorefrontLocale::class,
    ]);
// Web app manifest: the home-screen / "install app" icon follows the Favicon set in Admin > Settings.
Route::get('/manifest.webmanifest', function () {
    $icon = store_favicon_url();
    $icons = $icon ? [
        ['src' => $icon, 'sizes' => '512x512', 'purpose' => 'any'],
        ['src' => $icon, 'sizes' => '192x192', 'purpose' => 'any'],
    ] : [];

    return response()->json([
        'id' => '/',
        'name' => config('aura.name', 'Aura & Oath'),
        'short_name' => 'Aura & Oath',
        'description' => 'Beauty, body care, household products, and everyday essentials — quietly confident.',
        'start_url' => '/',
        'scope' => '/',
        'display' => 'standalone',
        'background_color' => '#F7F3EE',
        'theme_color' => '#2C2A28',
        'icons' => $icons,
    ], 200, [
        'Content-Type' => 'application/manifest+json',
        'Cache-Control' => 'public, max-age=300',
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
})->name('manifest')->withoutMiddleware([
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    \Illuminate\Session\Middleware\AuthenticateSession::class,
    \App\Http\Middleware\SetStorefrontLocale::class,
]);
Route::get('/', HomeController::class)->name('home');
Route::get('/links', LinkHubController::class)->name('links.index');
Route::get('/shop', ShopController::class)->name('shop');
Route::get('/offers', [OfferController::class, 'index'])->name('offers.index');
Route::get('/offers/{slug}', [OfferController::class, 'show'])->name('offers.show');
Route::post('/offers/{slug}/cart', [CartController::class, 'storeOffer'])->name('offers.cart');
Route::get('/brands', [BrandController::class, 'index'])->name('brands.index');
Route::get('/search', SearchController::class)->name('search');
Route::get('/products/{slug}', [ProductController::class, 'show'])->name('products.show');

Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
Route::post('/cart', [CartController::class, 'store'])->name('cart.store');
Route::post('/buy-now', [CartController::class, 'buyNow'])->name('buy-now.store');
Route::post('/buy-now/offers/{slug}', [CartController::class, 'buyNowOffer'])->name('buy-now.offer');
Route::post('/cart/batch', [CartController::class, 'storeBatch'])->name('cart.batch');
Route::patch('/cart/{item}', [CartController::class, 'update'])->name('cart.update');
Route::delete('/cart/{item}', [CartController::class, 'destroy'])->name('cart.destroy');

Route::get('/track-order', [OrderController::class, 'track'])->middleware('throttle:order-lookup')->name('orders.track');
Route::get('/returns', [ReturnController::class, 'index'])->name('returns.index');
Route::post('/returns', [ReturnController::class, 'store'])->middleware('throttle:order-lookup')->name('returns.store');
Route::post('/orders/cancel', [OrderController::class, 'cancelLookup'])->middleware('throttle:order-lookup')->name('orders.cancel');

Route::get('/about', [PageController::class, 'about'])->name('pages.about');
Route::get('/contact', [PageController::class, 'contact'])->name('pages.contact');
Route::post('/contact', [PageController::class, 'contactSubmit'])->middleware('throttle:contact')->name('pages.contact.submit');
Route::get('/faq', [PageController::class, 'faq'])->name('pages.faq');
Route::get('/pages/{slug}', [PageController::class, 'show'])->name('pages.show');

Route::post('/newsletter', [NewsletterController::class, 'store'])->middleware('throttle:newsletter')->name('newsletter.store');

Route::get('/email/confirm/{user}', [EmailConfirmationController::class, 'confirm'])
    ->middleware('signed')
    ->name('email.confirm');

Route::match(['get', 'post'], '/payments/whish/callback/success', [WhishPaymentController::class, 'callbackSuccess'])
    ->middleware('throttle:payment-callback')
    ->name('payments.whish.callback.success');
Route::match(['get', 'post'], '/payments/whish/callback/failure', [WhishPaymentController::class, 'callbackFailure'])
    ->middleware('throttle:payment-callback')
    ->name('payments.whish.callback.failure');

Route::middleware('auth')->group(function () {
    Route::post('/email/confirm/resend', [EmailConfirmationController::class, 'resend'])
        ->middleware('throttle:6,1')
        ->name('email.confirm.resend');

    Route::get('/payments/whish/return/success/{order}', [WhishPaymentController::class, 'returnSuccess'])
        ->name('payments.whish.return.success');
    Route::get('/payments/whish/return/failure/{order}', [WhishPaymentController::class, 'returnFailure'])
        ->name('payments.whish.return.failure');
    Route::post('/payments/whish/continue/{order}', [WhishPaymentController::class, 'continue'])
        ->name('payments.whish.continue');

    Route::get('/checkout', [CheckoutController::class, 'create'])->name('checkout.create');
    Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');
    Route::post('/checkout/coupon', [CheckoutController::class, 'applyCoupon'])->name('checkout.coupon');

    Route::get('/wishlist', [WishlistController::class, 'index'])->name('wishlist.index');
    Route::post('/wishlist', [WishlistController::class, 'store'])->name('wishlist.store');
    Route::post('/wishlist/toggle', [WishlistController::class, 'toggle'])->name('wishlist.toggle');
    Route::delete('/wishlist/{item}', [WishlistController::class, 'destroy'])->name('wishlist.destroy');

    Route::get('/account', [AccountController::class, 'index'])->name('account.index');
    Route::put('/account', [AccountController::class, 'update'])->name('account.update');
    Route::put('/account/password', [AccountController::class, 'updatePassword'])->name('account.password');
    Route::get('/account/addresses', [AccountController::class, 'addresses'])->name('account.addresses');
    Route::post('/account/addresses', [AccountController::class, 'storeAddress'])->name('account.addresses.store');
    Route::delete('/account/addresses/{address}', [AccountController::class, 'destroyAddress'])->name('account.addresses.destroy');

    Route::get('/account/notifications', [NotificationController::class, 'index'])->name('account.notifications.index');
    Route::get('/account/notifications/feed', [NotificationController::class, 'feed'])->name('account.notifications.feed');
    Route::post('/account/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('account.notifications.read-all');
    Route::post('/account/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('account.notifications.read');

    Route::get('/push/status', [PushSubscriptionController::class, 'status'])->name('push.status');
    Route::post('/push/subscribe', [PushSubscriptionController::class, 'store'])->name('push.store');
    Route::delete('/push/subscribe', [PushSubscriptionController::class, 'destroy'])->name('push.destroy');

    Route::get('/account/orders', [OrderController::class, 'index'])->name('account.orders.index');
    Route::get('/account/orders/{order}', [OrderController::class, 'show'])->name('account.orders.show');
    Route::post('/account/orders/{order}/delivery/confirm', [OrderController::class, 'confirmDelivery'])->name('account.orders.delivery.confirm');
    Route::post('/account/orders/{order}/delivery/decline', [OrderController::class, 'declineDelivery'])->name('account.orders.delivery.decline');
    Route::post('/account/orders/{order}/cancel', [OrderController::class, 'cancel'])->name('account.orders.cancel');
});
