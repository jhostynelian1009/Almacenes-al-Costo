<?php

/**
 * Child process used by ConcurrencyTestCase to run one operation from an
 * independent MySQL connection. Prints a JSON result. Not meant to be run by hand.
 */

use App\DTOs\PaymentResponse;
use App\Exceptions\CheckoutOperationException;
use App\Exceptions\InventoryOperationException;
use App\Exceptions\OrderOperationException;
use App\Exceptions\PaymentOperationException;
use App\Exceptions\ProductDeletionException;
use App\Exceptions\PromotionOperationException;
use App\Jobs\UpdateInventoryOnPayment;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderStatusService;
use App\Services\Payments\PaymentService;
use App\Services\ProductDeletionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConcurrencyCheckout;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || ! str_ends_with((string) DB::getDatabaseName(), '_concurrency_test')) {
    fwrite(STDERR, 'Refusing to run outside the isolated concurrency database.');
    exit(1);
}

$operation = $argv[1];
$arguments = json_decode((string) getenv('CONCURRENCY_ARGUMENTS'), true);
$order = fn (): Order => Order::query()->findOrFail($arguments['order']);
$inventory = fn (): Inventory => Inventory::query()->findOrFail($arguments['inventory']);
$gatewayResult = function (PaymentResponse $response) use ($arguments): void {
    $service = app(PaymentService::class);
    (new ReflectionMethod($service, 'applyGatewayResult'))
        ->invoke($service, Payment::query()->findOrFail($arguments['payment']), $response);
};

try {
    match ($operation) {
        'cancel' => app(OrderStatusService::class)
            ->cancelPendingOrder($order(), User::query()->findOrFail($arguments['admin']), 'Cancelación concurrente'),
        'initialize' => app(PaymentService::class)
            ->initialize($order(), Payment::GATEWAY_MANUAL, Payment::METHOD_TRANSFER),
        'completed' => $gatewayResult(PaymentResponse::completed(transactionId: 'tx_concurrente')),
        'failed' => $gatewayResult(PaymentResponse::failed('Rechazado')),
        'release' => app(InventoryService::class)->release(
            $inventory(), $arguments['quantity'], idempotencyKey: $arguments['key'] ?? null,
        ),
        'settle' => (new UpdateInventoryOnPayment($order()))->handle(app(InventoryService::class)),
        'delete' => app(ProductDeletionService::class)->delete(Product::query()->findOrFail($arguments['product'])),
        'checkout' => ConcurrencyCheckout::place($arguments['cart'], $arguments['coupon'] ?? null, $arguments['token'] ?? null),
    };
    $result = ['outcome' => 'ok'];
} catch (OrderOperationException|PaymentOperationException|InventoryOperationException|CheckoutOperationException|ProductDeletionException|PromotionOperationException|ModelNotFoundException $exception) {
    $result = ['outcome' => 'rejected', 'message' => $exception->getMessage()];
} catch (Throwable $exception) {
    $result = ['outcome' => 'error', 'message' => $exception::class.': '.$exception->getMessage()];
}

echo json_encode($result);
