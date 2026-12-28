<?php

namespace Tests\Feature;

use App\DTOs\PaymentResponse;
use App\Enums\UserRole;
use App\Events\OrderApproved;
use App\Events\PaymentCompleted;
use App\Exceptions\PaymentOperationException;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\User;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use ReflectionMethod;
use RuntimeException;
use Tests\Support\GrantsOrderAccess;
use Tests\TestCase;

class OrderStatusHistoryTest extends TestCase
{
    use GrantsOrderAccess;
    use RefreshDatabase;

    public function test_order_status_histories_table_and_columns_exist_without_updated_at(): void
    {
        $this->assertTrue(Schema::hasTable('order_status_histories'));
        $this->assertTrue(Schema::hasColumns('order_status_histories', [
            'id',
            'order_id',
            'from_status',
            'to_status',
            'changed_by',
            'reason',
            'created_at',
        ]));
        $this->assertFalse(Schema::hasColumn('order_status_histories', 'updated_at'));
    }

    public function test_model_relationships_work_as_documented(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder();

        $history = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => null,
            'to_status' => Order::STATUS_PENDING_PAYMENT,
            'changed_by' => $admin->id,
            'reason' => 'Creación de prueba',
        ]);

        $this->assertTrue($history->order->is($order));
        $this->assertTrue($history->changedBy->is($admin));
        $this->assertTrue($order->statusHistories->contains($history));
        $this->assertTrue($admin->orderStatusHistories->contains($history));
        $this->assertNull(OrderStatusHistory::UPDATED_AT);
    }

    public function test_checkout_records_initial_null_to_pending_payment_history_and_is_idempotent(): void
    {
        $product = $this->makeProductWithStock(5);
        app(CartService::class)->add($product, 1);

        $checkoutService = app(CheckoutService::class);
        $checkoutService->storeCheckoutData([
            'customer_name' => 'Cliente Invitado',
            'customer_email' => 'invitado@example.com',
            'customer_phone' => '0991234567',
            'customer_identification' => '0912345678',
            'billing_province' => 'Guayas',
            'billing_city' => 'Guayaquil',
            'billing_address' => 'Calle 1',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
        ]);

        $order = $checkoutService->placeOrder();
        // Repeated call should be idempotent and not duplicate history
        $checkoutService->placeOrder();

        $histories = $order->statusHistories()->get();
        $this->assertCount(1, $histories);
        $this->assertNull($histories[0]->from_status);
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $histories[0]->to_status);
        $this->assertNull($histories[0]->changed_by);
        $this->assertNotNull($histories[0]->created_at);
    }

    public function test_receipt_upload_manual_rejection_and_approval_record_full_history(): void
    {
        Storage::fake('local');
        Event::fake([OrderApproved::class]);

        $order = $this->makeOrder(Order::STATUS_PENDING_PAYMENT);
        $admin = $this->makeAdmin();

        $this->post(route('orders.payment.upload', $order->reference), [
            'receipt' => UploadedFile::fake()->create('comprobante.pdf', 100, 'application/pdf'),
            'payment_method' => 'transfer',
        ])->assertRedirect(route('orders.confirmation', $order->reference));

        $this->actingAs($admin)->post(route('admin.payments.review', $order->id), [
            'action' => 'reject',
            'reason' => 'Imagen borrosa',
        ])->assertRedirect(route('admin.payments.show', $order->id));

        $this->post(route('orders.payment.upload', $order->reference), [
            'receipt' => UploadedFile::fake()->create('comprobante2.pdf', 100, 'application/pdf'),
            'payment_method' => 'transfer',
        ])->assertRedirect(route('orders.confirmation', $order->reference));

        $this->actingAs($admin)->post(route('admin.payments.review', $order->id), [
            'action' => 'approve',
        ])->assertRedirect(route('admin.payments.index'));

        $histories = $order->statusHistories()->orderBy('id')->get();
        $this->assertCount(4, $histories);

        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $histories[0]->from_status);
        $this->assertSame(Order::STATUS_VALIDATING, $histories[0]->to_status);
        $this->assertNull($histories[0]->changed_by);

        $this->assertSame(Order::STATUS_VALIDATING, $histories[1]->from_status);
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $histories[1]->to_status);
        $this->assertSame($admin->id, $histories[1]->changed_by);
        $this->assertSame('Imagen borrosa', $histories[1]->reason);

        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $histories[2]->from_status);
        $this->assertSame(Order::STATUS_VALIDATING, $histories[2]->to_status);

        $this->assertSame(Order::STATUS_VALIDATING, $histories[3]->from_status);
        $this->assertSame(Order::STATUS_APPROVED, $histories[3]->to_status);
        $this->assertSame($admin->id, $histories[3]->changed_by);
        $this->assertNull($histories[3]->reason);
    }

    public function test_gateway_webhook_records_automatic_transition_with_null_changed_by_without_duplicates(): void
    {
        Event::fake([PaymentCompleted::class]);
        config(['payment.deuna.enabled' => true, 'payment.deuna.webhook_secret' => 'test_webhook_secret_value']);

        $order = $this->makeOrder(Order::STATUS_PENDING_PAYMENT);
        Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => 'deuna',
            'payment_method' => 'deuna',
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ]);

        $body = json_encode([
            'id' => 'evt_history_001',
            'type' => 'payment.completed',
            'status' => 'paid',
            'transaction_id' => 'deuna_tx_hist_1',
            'metadata' => ['order_reference' => $order->reference],
        ]);
        $signature = hash_hmac('sha256', (string) $body, 'test_webhook_secret_value');

        $this->call('POST', route('payment.webhook', 'deuna'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEUNA_SIGNATURE' => $signature,
        ], (string) $body)->assertOk();

        // Duplicate webhook delivery must not create duplicate history
        $this->call('POST', route('payment.webhook', 'deuna'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEUNA_SIGNATURE' => $signature,
        ], (string) $body)->assertOk();

        $histories = $order->statusHistories()->get();
        $this->assertCount(1, $histories);
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $histories[0]->from_status);
        $this->assertSame(Order::STATUS_PAID, $histories[0]->to_status);
        $this->assertNull($histories[0]->changed_by);
    }

    public function test_late_gateway_completed_notification_does_not_reactivate_canceled_order(): void
    {
        Event::fake([PaymentCompleted::class]);
        config(['payment.deuna.enabled' => true, 'payment.deuna.webhook_secret' => 'test_webhook_secret_value']);

        $order = $this->makeOrder(Order::STATUS_CANCELED);
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => 'deuna',
            'payment_method' => 'deuna',
            'amount' => $order->total,
            'status' => Payment::STATUS_FAILED,
        ]);

        $body = json_encode([
            'id' => 'evt_late_completed_001',
            'type' => 'payment.completed',
            'status' => 'paid',
            'transaction_id' => 'deuna_tx_late_1',
            'metadata' => ['order_reference' => $order->reference],
        ]);
        $signature = hash_hmac('sha256', (string) $body, 'test_webhook_secret_value');

        $this->call('POST', route('payment.webhook', 'deuna'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEUNA_SIGNATURE' => $signature,
        ], (string) $body)->assertOk();

        $this->assertSame(Order::STATUS_CANCELED, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_FAILED, $payment->fresh()->status);
        $this->assertCount(0, $order->statusHistories()->get());
        $this->assertDatabaseHas('payment_transactions', [
            'payment_id' => $payment->id,
            'event_type' => PaymentTransaction::EVENT_ERROR,
        ]);
        Event::assertNotDispatched(PaymentCompleted::class);
    }

    public function test_status_change_is_atomic_when_history_insertion_fails(): void
    {
        Event::fake([OrderApproved::class]);

        $order = $this->makeOrder(Order::STATUS_VALIDATING);
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => 'manual',
            'payment_method' => 'transfer',
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ]);
        PaymentReceipt::query()->create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'file_path' => 'comprobantes/test.pdf',
            'payment_method' => 'transfer',
            'uploaded_at' => now(),
        ]);

        $eventName = 'eloquent.creating: '.OrderStatusHistory::class;
        Event::listen($eventName, function (): void {
            throw new RuntimeException('Simulated history failure');
        });

        try {
            app(PaymentService::class)->approveManualPayment($order, $payment);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated history failure', $e->getMessage());
        } finally {
            Event::forget($eventName);
        }

        $this->assertSame(Order::STATUS_VALIDATING, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertCount(0, $order->statusHistories()->get());
    }

    public function test_repeated_manual_approval_does_not_create_duplicate_history(): void
    {
        Event::fake([OrderApproved::class]);

        $order = $this->makeOrder(Order::STATUS_VALIDATING);
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => 'manual',
            'payment_method' => 'transfer',
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ]);

        $service = app(PaymentService::class);
        $service->approveManualPayment($order, $payment, $this->makeAdmin());

        try {
            $service->approveManualPayment($order->fresh(), $payment->fresh());
            $this->fail('Expected PaymentOperationException was not thrown.');
        } catch (PaymentOperationException) {
            // Expected
        }

        $this->assertCount(1, $order->statusHistories()->get());
    }

    public function test_order_status_history_records_are_immutable(): void
    {
        $order = $this->makeOrder();
        $history = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => null,
            'to_status' => Order::STATUS_PENDING_PAYMENT,
        ]);

        try {
            $history->update(['reason' => 'Alterado']);
            $this->fail('Expected LogicException on update.');
        } catch (LogicException) {
            // Expected
        }

        try {
            $history->delete();
            $this->fail('Expected LogicException on delete.');
        } catch (LogicException) {
            // Expected
        }

        $this->assertModelExists($history->fresh());
        $this->assertNull($history->fresh()->reason);
    }

    public function test_gateway_failure_records_canceled_history_with_null_actor(): void
    {
        Event::fake();

        $order = $this->makeOrder(Order::STATUS_PENDING_PAYMENT);
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => 'deuna',
            'payment_method' => 'deuna',
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ]);

        $service = app(PaymentService::class);
        $method = new ReflectionMethod($service, 'applyGatewayResult');
        $method->invoke($service, $payment, PaymentResponse::failed('Pago rechazado'));

        $histories = $order->statusHistories()->get();
        $this->assertCount(1, $histories);
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $histories[0]->from_status);
        $this->assertSame(Order::STATUS_CANCELED, $histories[0]->to_status);
        $this->assertNull($histories[0]->changed_by);
    }

    private function makeAdmin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
    }

    private function makeOrder(string $status = Order::STATUS_PENDING_PAYMENT): Order
    {
        return $this->asOrderOwner(Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Test',
            'customer_email' => 'cliente@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '25.00',
            'shipping_cost' => '0.00',
            'total' => '25.00',
            'status' => $status,
        ]));
    }

    private function makeProductWithStock(int $stock): Product
    {
        $product = Product::factory()
            ->for(Category::factory()->create())
            ->create(['is_active' => true, 'price' => '25.00']);

        $product->inventory()->update([
            'stock' => $stock,
            'reserved_stock' => 0,
            'min_stock' => 0,
        ]);

        return $product;
    }
}
