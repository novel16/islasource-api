<?php

use App\Http\Controllers\Api\V1\Admin\Auth\AuthController;
use App\Http\Controllers\Api\V1\Admin\Auth\TokenController;
use App\Http\Controllers\Api\V1\Admin\Blog\BlogPostController as AdminBlogPostController;
use App\Http\Controllers\Api\V1\Admin\Orders\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\Products\ProductController;
use App\Http\Controllers\Api\V1\Admin\Products\ProductImageController;
use App\Http\Controllers\Api\V1\Admin\Quotations\QuotationController as AdminQuotationController;
use App\Http\Controllers\Api\V1\Admin\Reports\SalesReportController;
use App\Http\Controllers\Api\V1\Admin\Reviews\OrderReviewController as AdminOrderReviewController;
use App\Http\Controllers\Api\V1\Admin\Rfqs\RfqController as AdminRfqController;
use App\Http\Controllers\Api\V1\Admin\Settings\SiteSettingController;
use App\Http\Controllers\Api\V1\PublicCatalog\AssistantChatController;
use App\Http\Controllers\Api\V1\PublicCatalog\GuestOrderController;
use App\Http\Controllers\Api\V1\PublicCatalog\GuestQuotationController;
use App\Http\Controllers\Api\V1\PublicCatalog\GuestRfqController;
use App\Http\Controllers\Api\V1\PublicCatalog\PublicBlogPostController;
use App\Http\Controllers\Api\V1\PublicCatalog\PublicProductController;
use App\Http\Controllers\Api\V1\PublicCatalog\PublicSiteSettingController;
use App\Http\Controllers\Api\V1\Webhooks\PayMongoWebhookController;
use App\Http\Middleware\EnsureActiveAdmin;
use App\Http\Middleware\PreventAuthResponseCaching;
use App\Models\Product;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/admin/auth')->name('api.v1.admin.auth.')
    ->middleware(PreventAuthResponseCaching::class)->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:admin-login')->name('login');

        Route::middleware(['auth:sanctum', EnsureActiveAdmin::class, 'throttle:admin-api'])
            ->group(function (): void {
                Route::get('/me', [AuthController::class, 'me'])->name('me');
                Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
                Route::post('/logout-all', [AuthController::class, 'logoutAll'])->name('logout-all');
                Route::post('/password', [AuthController::class, 'changePassword'])
                    ->middleware('throttle:admin-password')->name('password');
                Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
                Route::delete('/tokens/{token}', [TokenController::class, 'destroy'])
                    ->whereNumber('token')->name('tokens.destroy');
            });
    });

Route::bind('archivedProduct', fn (string $id): Product => Product::onlyTrashed()->findOrFail($id));

Route::prefix('v1')->name('api.v1.')
    ->group(function (): void {
        Route::get('/site-settings', [PublicSiteSettingController::class, 'show'])
            ->middleware('throttle:public-catalog')->name('site-settings.show');
        Route::post('/assistant/chat', AssistantChatController::class)
            ->middleware([PreventAuthResponseCaching::class, 'throttle:assistant-chat'])->name('assistant.chat');
        Route::get('/seafood', [PublicProductController::class, 'index'])
            ->middleware('throttle:public-catalog')->name('seafood.index');
        Route::get('/seafood/{slug}', [PublicProductController::class, 'show'])
            ->where('slug', '[a-z0-9-]+')->middleware('throttle:public-catalog')->name('seafood.show');
        Route::get('/seafood/{slug}/reviews', [PublicProductController::class, 'reviews'])
            ->where('slug', '[a-z0-9-]+')->middleware('throttle:public-catalog')->name('seafood.reviews');
        Route::get('/blog', [PublicBlogPostController::class, 'index'])
            ->middleware('throttle:public-catalog')->name('blog.index');
        Route::get('/blog/{slug}', [PublicBlogPostController::class, 'show'])
            ->where('slug', '[a-z0-9-]+')->middleware('throttle:public-catalog')->name('blog.show');
        Route::post('/quote-requests/send-code', [GuestRfqController::class, 'sendCode'])
            ->middleware([PreventAuthResponseCaching::class, 'throttle:quote-otp'])->name('quote-requests.send-code');
        Route::post('/quote-requests', [GuestRfqController::class, 'store'])
            ->middleware('throttle:quote-submit')->name('quote-requests.store');
        Route::middleware(PreventAuthResponseCaching::class)->group(function (): void {
            Route::get('/quote-requests/schedule/{token}', [GuestRfqController::class, 'showSchedule'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-read')->name('quote-requests.schedule.show');
            Route::post('/quote-requests/schedule/{token}/respond', [GuestRfqController::class, 'respondSchedule'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('quote-requests.schedule.respond');
            Route::get('/quotations/{token}', [GuestQuotationController::class, 'show'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-read')->name('quotations.show');
            Route::post('/quotations/{token}/accept', [GuestQuotationController::class, 'accept'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('quotations.accept');
            Route::post('/quotations/{token}/decline', [GuestQuotationController::class, 'decline'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('quotations.decline');
            Route::get('/orders/{token}', [GuestOrderController::class, 'show'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-read')->name('orders.show');
            Route::post('/orders/{token}/checkout', [GuestOrderController::class, 'checkout'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('orders.checkout');
            Route::post('/orders/{token}/verify-payment', [GuestOrderController::class, 'verifyPayment'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('orders.verify-payment');
            Route::post('/orders/{token}/messages', [GuestOrderController::class, 'storeMessage'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('orders.messages.store');
            Route::post('/orders/{token}/receive', [GuestOrderController::class, 'confirmReceived'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('orders.receive');
            Route::post('/orders/{token}/review', [GuestOrderController::class, 'storeReview'])
                ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:guest-action')->name('orders.review.store');
        });
        Route::post('/webhooks/paymongo', [PayMongoWebhookController::class, 'handle'])
            ->middleware('throttle:paymongo-webhook')->name('webhooks.paymongo');
    });

Route::prefix('v1/admin')->name('api.v1.admin.')
    ->middleware([PreventAuthResponseCaching::class, 'auth:sanctum', EnsureActiveAdmin::class, 'throttle:admin-api'])
    ->group(function (): void {
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}', [ProductController::class, 'show'])->whereNumber('product')->name('products.show');
        Route::patch('/products/{product}', [ProductController::class, 'update'])->whereNumber('product')->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->whereNumber('product')->name('products.destroy');
        Route::post('/products/{archivedProduct}/restore', [ProductController::class, 'restore'])
            ->whereNumber('archivedProduct')->name('products.restore');
        Route::post('/product-images', [ProductImageController::class, 'store'])
            ->middleware('throttle:admin-heavy')->name('product-images.store');
        Route::get('/blog-posts', [AdminBlogPostController::class, 'index'])->name('blog-posts.index');
        Route::post('/blog-posts', [AdminBlogPostController::class, 'store'])->name('blog-posts.store');
        Route::get('/blog-posts/{blogPost}', [AdminBlogPostController::class, 'show'])->whereNumber('blogPost')->name('blog-posts.show');
        Route::patch('/blog-posts/{blogPost}', [AdminBlogPostController::class, 'update'])->whereNumber('blogPost')->name('blog-posts.update');
        Route::delete('/blog-posts/{blogPost}', [AdminBlogPostController::class, 'destroy'])->whereNumber('blogPost')->name('blog-posts.destroy');
        Route::get('/rfqs', [AdminRfqController::class, 'index'])->name('rfqs.index');
        Route::get('/rfqs/{rfq}', [AdminRfqController::class, 'show'])->whereNumber('rfq')->name('rfqs.show');
        Route::patch('/rfqs/{rfq}', [AdminRfqController::class, 'update'])->whereNumber('rfq')->name('rfqs.update');
        Route::post('/rfqs/{rfq}/notes', [AdminRfqController::class, 'storeNote'])->whereNumber('rfq')->name('rfqs.notes.store');
        Route::post('/rfqs/{rfq}/supply-notice', [AdminRfqController::class, 'sendSupplyNotice'])
            ->whereNumber('rfq')->middleware('throttle:admin-heavy')->name('rfqs.supply-notice');
        Route::post('/rfqs/{rfq}/quotations', [AdminQuotationController::class, 'store'])->whereNumber('rfq')->name('rfqs.quotations.store');
        Route::get('/quotations', [AdminQuotationController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/{quotation}', [AdminQuotationController::class, 'show'])->whereNumber('quotation')->name('quotations.show');
        Route::patch('/quotations/{quotation}', [AdminQuotationController::class, 'update'])->whereNumber('quotation')->name('quotations.update');
        Route::delete('/quotations/{quotation}', [AdminQuotationController::class, 'destroy'])->whereNumber('quotation')->name('quotations.destroy');
        Route::post('/quotations/{quotation}/send', [AdminQuotationController::class, 'send'])
            ->whereNumber('quotation')->middleware('throttle:admin-heavy')->name('quotations.send');
        Route::post('/quotations/{quotation}/resend', [AdminQuotationController::class, 'resend'])
            ->whereNumber('quotation')->middleware('throttle:admin-heavy')->name('quotations.resend');
        Route::post('/quotations/{quotation}/cancel', [AdminQuotationController::class, 'cancel'])->whereNumber('quotation')->name('quotations.cancel');
        Route::post('/quotations/{quotation}/revise', [AdminQuotationController::class, 'revise'])->whereNumber('quotation')->name('quotations.revise');
        Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->whereNumber('order')->name('orders.show');
        Route::patch('/orders/{order}', [AdminOrderController::class, 'update'])->whereNumber('order')->name('orders.update');
        Route::post('/orders/{order}/messages', [AdminOrderController::class, 'storeMessage'])
            ->whereNumber('order')->middleware('throttle:admin-heavy')->name('orders.messages.store');
        Route::get('/reviews', [AdminOrderReviewController::class, 'index'])->name('reviews.index');
        Route::patch('/reviews/{orderReview}', [AdminOrderReviewController::class, 'update'])
            ->whereNumber('orderReview')->name('reviews.update');
        Route::get('/reports/sales', SalesReportController::class)->name('reports.sales');
        Route::get('/settings', [SiteSettingController::class, 'show'])->name('settings.show');
        Route::put('/settings', [SiteSettingController::class, 'update'])->name('settings.update');
        Route::post('/settings/reset', [SiteSettingController::class, 'reset'])->name('settings.reset');
    });
