<?php

use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\InventoryAlertController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\InventoryMinimumStockController;
use App\Http\Controllers\Admin\InventoryMovementController;
use App\Http\Controllers\Admin\OrderController;
use App\Http\Controllers\Admin\PaymentReceiptController;
use App\Http\Controllers\Admin\PaymentReviewController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\PromotionController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\DatafastPaymentController;
use App\Http\Controllers\OrderConfirmationController;
use App\Http\Controllers\OrderRecoveryController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PublicCategoryController;
use App\Http\Controllers\PublicPageController;
use App\Http\Controllers\PublicProductController;
use Illuminate\Support\Facades\Route;

Route::controller(PublicPageController::class)->group(function () {
    Route::get('/', 'home')->name('home');
    Route::get('/promociones', 'promotions')->name('promotions.index');
    Route::get('/informacion', 'information')->name('information');
});

Route::get('/catalogo', [PublicProductController::class, 'index'])
    ->name('catalog.index');

Route::get('/product/{product:slug}', [PublicProductController::class, 'show'])
    ->name('catalog.show');

Route::get('/categorias', [PublicCategoryController::class, 'index'])
    ->name('categories.index');

Route::get('/carrito', [CartController::class, 'index'])->name('cart.index');
Route::post('/carrito/items', [CartController::class, 'store'])->name('cart.items.store');
Route::patch('/carrito/items/{product:slug}', [CartController::class, 'update'])->name('cart.items.update');
Route::delete('/carrito/items/{product:slug}', [CartController::class, 'destroy'])->name('cart.items.destroy');
Route::delete('/carrito', [CartController::class, 'clear'])->name('cart.clear');

Route::get('/checkout', [CheckoutController::class, 'create'])->name('checkout.create');
Route::post('/checkout/coupon', [CheckoutController::class, 'applyCoupon'])->name('checkout.coupon.store');
Route::delete('/checkout/coupon', [CheckoutController::class, 'removeCoupon'])->name('checkout.coupon.destroy');
Route::post('/checkout/review', [CheckoutController::class, 'review'])->name('checkout.review');
Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');

Route::controller(OrderRecoveryController::class)->prefix('recuperar-pedido')->name('orders.recovery.')->group(function () {
    Route::get('/', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/codigo', 'code')->name('code');
    Route::post('/codigo', 'verify')->name('verify');
});

Route::get('/pedido/{orderReference}/confirmacion', [OrderConfirmationController::class, 'show'])
    ->middleware('order.owner')
    ->name('orders.confirmation');

// EP-005: Payment routes
Route::get('/pedido/{orderReference}/pago', [PaymentController::class, 'show'])
    ->middleware('order.owner')
    ->name('orders.payment.show');
Route::post('/pedido/{orderReference}/pago/procesar', [PaymentController::class, 'process'])
    ->middleware('order.owner')
    ->name('orders.payment.process');
Route::post('/pedido/{orderReference}/pago/comprobante', [PaymentController::class, 'uploadReceipt'])
    ->middleware('order.owner')
    ->name('orders.payment.upload');
Route::get('/pedido/{orderReference}/pago/datafast/{paymentReference}', [DatafastPaymentController::class, 'widget'])
    ->where('paymentReference', '[A-Za-z0-9-]{10,80}')
    ->middleware('order.owner')
    ->name('orders.payment.datafast.widget');
// Gateway returns also arrive from external servers, without the customer session: they are
// always processed, but the controllers only show the order to its owner.
Route::get('/pedido/{orderReference}/pago/datafast/{paymentReference}/resultado', [DatafastPaymentController::class, 'result'])
    ->where('paymentReference', '[A-Za-z0-9-]{10,80}')
    ->name('orders.payment.datafast.result');
Route::get('/pago/retorno/{gateway}', [PaymentController::class, 'callback'])
    ->name('payment.callback');

// EP-005: Webhook endpoint — excluded from CSRF (see bootstrap/app.php or VerifyCsrfToken)
Route::post('/api/payment/webhook/{gateway}', [PaymentWebhookController::class, 'handleWebhook'])
    ->name('payment.webhook')->withoutMiddleware(['web']);

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->name('login.store');
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->name('password.update');
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::get('/admin', [DashboardController::class, 'index'])
    ->middleware(['auth', 'active'])
    ->name('admin.dashboard');

Route::middleware(['auth', 'active', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('inventory', [InventoryController::class, 'index'])
            ->name('inventory.index');
        Route::get('inventory/alerts', [InventoryAlertController::class, 'index'])
            ->name('inventory.alerts');
        Route::get('inventory/{inventory}', [InventoryController::class, 'show'])
            ->name('inventory.show');
        Route::patch('inventory/{inventory}/minimum-stock', [InventoryMinimumStockController::class, 'update'])
            ->name('inventory.minimum-stock.update');
        Route::get('inventory/{inventory}/movements/create', [InventoryMovementController::class, 'create'])
            ->name('inventory.movements.create');
        Route::post('inventory/{inventory}/movements', [InventoryMovementController::class, 'store'])
            ->name('inventory.movements.store');
        Route::resource('products', ProductController::class);
        Route::get('categories/tree', [CategoryController::class, 'tree'])
            ->name('categories.tree');
        Route::patch('categories/{category}/status', [CategoryController::class, 'updateStatus'])
            ->name('categories.status');
        Route::resource('categories', CategoryController::class);

        // EP-009: Order management
        Route::get('orders', [OrderController::class, 'index'])
            ->name('orders.index');
        Route::get('orders/{id}', [OrderController::class, 'show'])
            ->whereNumber('id')
            ->name('orders.show');
        Route::patch('orders/{id}/status', [OrderController::class, 'updateStatus'])
            ->whereNumber('id')
            ->name('orders.status.update');
        Route::post('orders/{id}/cancel', [OrderController::class, 'cancel'])
            ->whereNumber('id')
            ->name('orders.cancel');

        // EP-010: Customers (read-only)
        Route::get('customers', [CustomerController::class, 'index'])
            ->name('customers.index');

        // EP-011: Coupons (never deleted, only deactivated)
        Route::patch('promotions/{promotion}/status', [PromotionController::class, 'updateStatus'])
            ->name('promotions.status');
        Route::resource('promotions', PromotionController::class)->except(['show', 'destroy']);

        // EP-005: Payment review
        Route::get('payments', [PaymentReviewController::class, 'index'])
            ->name('payments.index');
        Route::get('payments/{id}', [PaymentReviewController::class, 'show'])
            ->name('payments.show');
        Route::post('payments/{id}/review', [PaymentReviewController::class, 'review'])
            ->name('payments.review');
        Route::get('payments/{id}/receipt', [PaymentReceiptController::class, 'download'])
            ->name('payments.receipt.download');
    });
