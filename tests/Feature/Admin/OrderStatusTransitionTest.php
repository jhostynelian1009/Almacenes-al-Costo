<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Exceptions\OrderOperationException;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class OrderStatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthorized_users_cannot_update_order_status(): void
    {
        $order = $this->makeOrder(Order::STATUS_APPROVED);

        $this->patch(route('admin.orders.status.update', $order->id), [
            'status' => Order::STATUS_PREPARING,
        ])->assertRedirect(route('login'));

        $employee = User::factory()->create([
            'role' => UserRole::Employee,
            'is_active' => true,
        ]);

        $this->actingAs($employee)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
            ])
            ->assertForbidden();

        $inactiveAdmin = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => false,
        ]);

        $this->actingAs($inactiveAdmin)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
            ])
            ->assertRedirect(route('login'));

        $this->assertSame(Order::STATUS_APPROVED, $order->fresh()->status);
    }

    public function test_allowed_operational_transitions_from_approved_through_delivered_work_and_record_history(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder(Order::STATUS_APPROVED);

        // approved -> preparing
        $this->actingAs($admin)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
                'reason' => 'Empacando productos',
            ])
            ->assertRedirect(route('admin.orders.show', $order->id))
            ->assertSessionHas('success');

        $this->assertSame(Order::STATUS_PREPARING, $order->fresh()->status);

        // preparing -> shipped
        $this->actingAs($admin)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_SHIPPED,
                'reason' => 'Entregado al courier',
            ])
            ->assertRedirect(route('admin.orders.show', $order->id));

        $this->assertSame(Order::STATUS_SHIPPED, $order->fresh()->status);

        // shipped -> delivered
        $this->actingAs($admin)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_DELIVERED,
            ])
            ->assertRedirect(route('admin.orders.show', $order->id));

        $this->assertSame(Order::STATUS_DELIVERED, $order->fresh()->status);
        $this->assertSame(0, InventoryMovement::query()->count());

        $histories = $order->statusHistories()->orderBy('id')->get();
        $this->assertCount(3, $histories);

        $this->assertSame(Order::STATUS_APPROVED, $histories[0]->from_status);
        $this->assertSame(Order::STATUS_PREPARING, $histories[0]->to_status);
        $this->assertSame($admin->id, $histories[0]->changed_by);
        $this->assertSame('Empacando productos', $histories[0]->reason);

        $this->assertSame(Order::STATUS_PREPARING, $histories[1]->from_status);
        $this->assertSame(Order::STATUS_SHIPPED, $histories[1]->to_status);
        $this->assertSame($admin->id, $histories[1]->changed_by);
        $this->assertSame('Entregado al courier', $histories[1]->reason);

        $this->assertSame(Order::STATUS_SHIPPED, $histories[2]->from_status);
        $this->assertSame(Order::STATUS_DELIVERED, $histories[2]->to_status);
        $this->assertSame($admin->id, $histories[2]->changed_by);
        $this->assertNull($histories[2]->reason);
    }

    public function test_paid_to_preparing_transition_is_allowed_without_inventory_movements(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder(Order::STATUS_PAID);

        $this->actingAs($admin)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
            ])
            ->assertRedirect(route('admin.orders.show', $order->id))
            ->assertSessionHas('success');

        $this->assertSame(Order::STATUS_PREPARING, $order->fresh()->status);
        $this->assertSame(0, InventoryMovement::query()->count());

        $history = $order->statusHistories()->firstOrFail();
        $this->assertSame(Order::STATUS_PAID, $history->from_status);
        $this->assertSame(Order::STATUS_PREPARING, $history->to_status);
        $this->assertSame($admin->id, $history->changed_by);
    }

    public function test_skips_and_backward_transitions_are_rejected(): void
    {
        $admin = $this->makeAdmin();

        $cases = [
            [Order::STATUS_APPROVED, Order::STATUS_SHIPPED],
            [Order::STATUS_APPROVED, Order::STATUS_DELIVERED],
            [Order::STATUS_PAID, Order::STATUS_SHIPPED],
            [Order::STATUS_PAID, Order::STATUS_DELIVERED],
            [Order::STATUS_PREPARING, Order::STATUS_DELIVERED],
            [Order::STATUS_SHIPPED, Order::STATUS_PREPARING],
        ];

        foreach ($cases as [$from, $to]) {
            $order = $this->makeOrder($from);

            $this->actingAs($admin)
                ->from(route('admin.orders.show', $order->id))
                ->patch(route('admin.orders.status.update', $order->id), [
                    'status' => $to,
                ])
                ->assertRedirect(route('admin.orders.show', $order->id))
                ->assertSessionHas('error');

            $this->assertSame($from, $order->fresh()->status);
            $this->assertCount(0, $order->statusHistories()->get());
        }
    }

    public function test_transitions_from_pending_payment_validating_and_terminal_states_are_rejected(): void
    {
        $admin = $this->makeAdmin();

        $blockedFromStatuses = [
            Order::STATUS_PENDING_PAYMENT,
            Order::STATUS_VALIDATING,
            Order::STATUS_CANCELED,
            Order::STATUS_DELIVERED,
        ];

        foreach ($blockedFromStatuses as $from) {
            $order = $this->makeOrder($from);

            foreach ([Order::STATUS_PREPARING, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED] as $to) {
                $this->actingAs($admin)
                    ->from(route('admin.orders.show', $order->id))
                    ->patch(route('admin.orders.status.update', $order->id), [
                        'status' => $to,
                    ])
                    ->assertRedirect(route('admin.orders.show', $order->id))
                    ->assertSessionHas('error');

                $this->assertSame($from, $order->fresh()->status);
                $this->assertCount(0, $order->statusHistories()->get());
            }
        }
    }

    public function test_approved_and_paid_targets_are_rejected_by_http_and_service(): void
    {
        $admin = $this->makeAdmin();
        $service = app(OrderStatusService::class);

        foreach ([Order::STATUS_PENDING_PAYMENT, Order::STATUS_VALIDATING, Order::STATUS_PREPARING] as $from) {
            $order = $this->makeOrder($from);

            foreach ([Order::STATUS_APPROVED, Order::STATUS_PAID] as $forbiddenTarget) {
                $this->actingAs($admin)
                    ->from(route('admin.orders.show', $order->id))
                    ->patch(route('admin.orders.status.update', $order->id), [
                        'status' => $forbiddenTarget,
                    ])
                    ->assertRedirect(route('admin.orders.show', $order->id))
                    ->assertSessionHasErrors(['status']);

                $this->assertSame($from, $order->fresh()->status);

                try {
                    $service->transition($order, $forbiddenTarget, $admin);
                    $this->fail('Expected OrderOperationException was not thrown.');
                } catch (OrderOperationException) {
                    // Expected
                }
            }
        }
    }

    public function test_transition_is_atomic_when_history_insertion_fails(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder(Order::STATUS_APPROVED);

        $eventName = 'eloquent.creating: '.OrderStatusHistory::class;
        Event::listen($eventName, function (): void {
            throw new RuntimeException('Simulated history failure');
        });

        try {
            app(OrderStatusService::class)->transition($order, Order::STATUS_PREPARING, $admin, 'Test');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated history failure', $e->getMessage());
        } finally {
            Event::forget($eventName);
        }

        $this->assertSame(Order::STATUS_APPROVED, $order->fresh()->status);
        $this->assertCount(0, $order->statusHistories()->get());
    }

    public function test_repeated_transition_request_is_rejected_without_duplicate_history(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder(Order::STATUS_APPROVED);

        $this->actingAs($admin)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
            ])
            ->assertRedirect(route('admin.orders.show', $order->id))
            ->assertSessionHas('success');

        $this->actingAs($admin)
            ->from(route('admin.orders.show', $order->id))
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
            ])
            ->assertRedirect(route('admin.orders.show', $order->id))
            ->assertSessionHas('error');

        $this->assertSame(Order::STATUS_PREPARING, $order->fresh()->status);
        $this->assertCount(1, $order->statusHistories()->get());
    }

    public function test_order_page_still_renders_after_the_reason_is_sent_as_a_list(): void
    {
        $order = $this->makeOrder(Order::STATUS_APPROVED);
        $show = route('admin.orders.show', $order->id);

        $this->actingAs($this->makeAdmin())
            ->from($show)
            ->patch(route('admin.orders.status.update', $order->id), [
                'status' => Order::STATUS_PREPARING,
                'reason' => ['x'],
            ])
            ->assertRedirect($show)
            ->assertSessionHasErrors('reason');

        $this->get($show)->assertOk()->assertSee('is-invalid', false);
        $this->assertSame(Order::STATUS_APPROVED, $order->fresh()->status);
    }

    public function test_show_view_renders_transition_form_only_for_non_terminal_operational_statuses(): void
    {
        $admin = $this->makeAdmin();

        $approvedOrder = $this->makeOrder(Order::STATUS_APPROVED);
        $this->actingAs($admin)
            ->get(route('admin.orders.show', $approvedOrder->id))
            ->assertOk()
            ->assertSee('Gestión operativa de estado')
            ->assertSee('Confirmar cambio de estado');

        foreach ([Order::STATUS_PENDING_PAYMENT, Order::STATUS_VALIDATING, Order::STATUS_DELIVERED, Order::STATUS_CANCELED] as $status) {
            $order = $this->makeOrder($status);
            $this->actingAs($admin)
                ->get(route('admin.orders.show', $order->id))
                ->assertOk()
                ->assertDontSee('Gestión operativa de estado')
                ->assertDontSee('Confirmar cambio de estado');
        }
    }

    private function makeAdmin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
    }

    private function makeOrder(string $status): Order
    {
        return Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Transicion',
            'customer_email' => 'transicion@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => $status,
        ]);
    }
}
