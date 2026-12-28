# Documento: Mapa de Rutas de Laravel

> **Alineación MVP:** El checkout genera órdenes sin login. `/admin` se protege desde EP-002. Webhook/callback de pasarela se conservan como diseño futuro y no se registran en el MVP.

## 1. Objetivos del Documento
Especificar detalladamente las rutas HTTP de la aplicación en Laravel, indicando sus métodos, URLs, nombres de ruta y los controladores asociados.

## 2. Mapa de Rutas (`routes/web.php`)

### Rutas Públicas (Cliente)
```php
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/catalog', [ProductController::class, 'index'])->name('catalog.index');
Route::get('/product/{product:slug}', [ProductController::class, 'show'])->name('catalog.show');

// Carrito (Lógica en frontend, pero se definen vistas de renderizado)
Route::get('/cart', [CartController::class, 'index'])->name('cart.index');
Route::get('/checkout', [CheckoutController::class, 'index'])->name('checkout.index');
Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');

// Confirmación y Pagos
Route::get('/order/{order_number}/payment', [PaymentController::class, 'showPaymentDetails'])->name('order.payment');
Route::post('/order/{order_number}/payment/process', [PaymentController::class, 'processPayment'])->name('order.payment.process');
Route::post('/order/{order_number}/payment/upload', [PaymentController::class, 'uploadReceipt'])->name('order.payment.upload');
Route::get('/payment/callback/{gateway}', [PaymentController::class, 'handleCallback'])->name('payment.callback');
Route::get('/order/{order_number}/confirmation', [PaymentController::class, 'confirmation'])->name('order.confirmation');
Route::post('/order/{order_number}/register', [CheckoutController::class, 'registerAfterPurchase'])->name('order.register');

// Webhooks Públicos (Excluídos de protección CSRF en el middleware de Laravel)
Route::post('/api/payment/webhook/{gateway}', [PaymentWebhookController::class, 'handleWebhook'])->name('payment.webhook');
```

#### Contrato de la ruta pública de producto

La URL pública resultante conserva el formato `GET /product/{slug}` y el nombre `catalog.show`. La sintaxis `{product:slug}` declara que el route model binding de Laravel resuelve exclusivamente mediante `Product.slug`; nunca utiliza `products.id` ni `products.sku`. La ruta admite únicamente GET/HEAD y no habilita operaciones públicas de creación, modificación o eliminación.

Un slug inexistente o perteneciente a un producto no visible responde 404 sin revelar si el registro existe internamente. Disponer de slug no vuelve público al producto: FT-003.4 exige que esté activo, no eliminado lógicamente, asociado a una categoría activa cuyos ancestros estén activos y que tenga un registro Inventory. La generación del slug está controlada por el servidor y no acepta valores enviados libremente durante el alta administrativa. Las vistas mantienen el escape normal de Blade y no existen rutas públicas de mutación para Product.

#### Recuperación de pedidos de invitados (RFC-11)

```php
Route::controller(OrderRecoveryController::class)->prefix('recuperar-pedido')->name('orders.recovery.')->group(function () {
    Route::get('/', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::get('/codigo', 'code')->name('code');
    Route::post('/codigo', 'verify')->name('verify');
});
```

Son rutas públicas sin parámetros: la referencia y el código viajan únicamente en el cuerpo de solicitudes POST con protección CSRF. La autorización obtenida se aplica después mediante el middleware `order.owner` (`EnsureOrderOwner`) de las rutas públicas del pedido, que responde 404 si la sesión no tiene acceso.

### Fragmento de Rutas Protegidas — Pagos y Pedidos (`/admin`, Middleware `auth`, `active`, `admin`)

> **Nota:** El siguiente bloque es un **fragmento** centrado en EP-005 y EP-009; **no** representa el mapa completo de rutas administrativas. Las demás rutas existentes en `routes/web.php` (`admin.dashboard`, `admin.products.*`, `admin.categories.*`, `admin.inventory.*`) permanecen sin cambios.

```php
Route::middleware(['auth', 'active', 'admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        // EP-005 (existentes): Revisión de pagos manuales y comprobantes
        Route::get('payments', [PaymentReviewController::class, 'index'])->name('payments.index');
        Route::get('payments/{id}', [PaymentReviewController::class, 'show'])->name('payments.show');
        Route::post('payments/{id}/review', [PaymentReviewController::class, 'review'])->name('payments.review');
        Route::get('payments/{id}/receipt', [PaymentReceiptController::class, 'download'])->name('payments.receipt.download');

        // EP-009 (planificadas): Gestión operativa de pedidos
        Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('orders/{id}', [OrderController::class, 'show'])->name('orders.show');
        Route::patch('orders/{id}/status', [OrderController::class, 'updateStatus'])->name('orders.status.update');
        Route::post('orders/{id}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
    });
```

> *Nota:* Las rutas `admin.payments.*` ya existen (EP-005) y continúan siendo el único punto de aprobación/rechazo y descarga de comprobantes manuales. En el código actual de EP-005, el parámetro `{id}` de `admin.payments.show`, `admin.payments.review` y `admin.payments.receipt.download` corresponde al **`id` del pedido (`Order::findOrFail($id)`)**. Las rutas `admin.orders.*` se incorporarán en EP-009 sin duplicar EP-005.

## 3. Referencias y Dependencias
*   [06-backend/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/README.md)
*   [06-backend/02-controllers.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/02-controllers.md)
