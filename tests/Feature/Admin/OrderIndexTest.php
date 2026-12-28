<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_access_admin_orders_index(): void
    {
        $this->get(route('admin.orders.index'))
            ->assertRedirect(route('login'));
    }

    public function test_non_admin_and_inactive_admin_cannot_access_admin_orders_index(): void
    {
        $employee = User::factory()->create([
            'role' => UserRole::Employee,
            'is_active' => true,
        ]);

        $inactiveAdmin = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => false,
        ]);

        $this->actingAs($employee)
            ->get(route('admin.orders.index'))
            ->assertForbidden();

        $this->actingAs($inactiveAdmin)
            ->get(route('admin.orders.index'))
            ->assertRedirect(route('login'));
    }

    public function test_active_admin_can_access_orders_index_and_sidebar_link_is_enabled(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get(route('admin.orders.index'));

        $response->assertOk();
        $response->assertSee('Pedidos');
        $response->assertSee('href="'.route('admin.orders.index').'"', false);
        $response->assertSee('No hay pedidos registrados');
    }

    public function test_orders_index_lists_relevant_columns_and_paginates_fifteen_per_page(): void
    {
        $admin = $this->makeAdmin();

        for ($i = 1; $i <= 16; $i++) {
            $this->makeOrder([
                'customer_name' => sprintf('Cliente %02d', $i),
                'total' => number_format(10 + $i, 2, '.', ''),
                'created_at' => now()->subMinutes(20 - $i),
            ]);
        }

        $firstPage = $this->actingAs($admin)->get(route('admin.orders.index'));

        $firstPage->assertOk();
        $firstPage->assertSee('Cliente 16');
        $firstPage->assertDontSee('Cliente 01');
        $firstPage->assertSee('$ 26.00');
        $firstPage->assertSee('Retiro en tienda');
        $firstPage->assertSee('Pendiente de pago');

        $secondPage = $this->actingAs($admin)->get(route('admin.orders.index', ['page' => 2]));

        $secondPage->assertOk();
        $secondPage->assertSee('Cliente 01');
        $secondPage->assertDontSee('Cliente 16');
    }

    public function test_orders_index_searches_by_reference(): void
    {
        $admin = $this->makeAdmin();
        $target = $this->makeOrder([
            'reference' => '01JTARGETREF00000000000001',
            'customer_name' => 'Ana Perez',
        ]);
        $other = $this->makeOrder([
            'reference' => '01JOTHERREF000000000000002',
            'customer_name' => 'Luis Gomez',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.orders.index', [
            'q' => 'TARGETREF',
        ]));

        $response->assertOk();
        $response->assertSee($target->reference);
        $response->assertDontSee($other->reference);
    }

    public function test_orders_index_searches_by_customer_fields_with_grouped_or_conditions(): void
    {
        $admin = $this->makeAdmin();

        $byName = $this->makeOrder([
            'customer_name' => 'Carlos Mendoza',
            'customer_email' => 'carlos@example.com',
            'customer_identification' => '0911111111',
            'status' => Order::STATUS_APPROVED,
        ]);
        $byEmail = $this->makeOrder([
            'customer_name' => 'Maria Lopez',
            'customer_email' => 'mendoza.vip@example.com',
            'customer_identification' => '0922222222',
            'status' => Order::STATUS_APPROVED,
        ]);
        $byIdentification = $this->makeOrder([
            'customer_name' => 'Pedro Ruiz',
            'customer_email' => 'pedro@example.com',
            'customer_identification' => '1799887766',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);
        $wrongStatus = $this->makeOrder([
            'customer_name' => 'Sofia Mendoza',
            'customer_email' => 'sofia@example.com',
            'customer_identification' => '0933333333',
            'status' => Order::STATUS_CANCELED,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.orders.index', [
            'q' => 'Mendoza',
            'status' => Order::STATUS_APPROVED,
        ]));

        $response->assertOk();
        $response->assertSee($byName->reference);
        $response->assertSee($byEmail->reference);
        $response->assertDontSee($byIdentification->reference);
        $response->assertDontSee($wrongStatus->reference);

        $idResponse = $this->actingAs($admin)->get(route('admin.orders.index', [
            'q' => '1799887766',
        ]));

        $idResponse->assertOk();
        $idResponse->assertSee($byIdentification->reference);
        $idResponse->assertDontSee($byName->reference);
    }

    public function test_orders_index_filters_by_status_delivery_method_and_date_range(): void
    {
        $admin = $this->makeAdmin();

        $matching = $this->makeOrder([
            'customer_name' => 'Coincidencia Exacta',
            'status' => 'preparing',
            'delivery_method' => Order::DELIVERY_HOME,
            'created_at' => '2026-12-10 14:30:00',
        ]);
        $wrongStatus = $this->makeOrder([
            'customer_name' => 'Otro Estado',
            'status' => Order::STATUS_PENDING_PAYMENT,
            'delivery_method' => Order::DELIVERY_HOME,
            'created_at' => '2026-12-10 14:30:00',
        ]);
        $wrongDelivery = $this->makeOrder([
            'customer_name' => 'Otra Entrega',
            'status' => 'preparing',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'created_at' => '2026-12-10 14:30:00',
        ]);
        $outsideDate = $this->makeOrder([
            'customer_name' => 'Fuera de Fecha',
            'status' => 'preparing',
            'delivery_method' => Order::DELIVERY_HOME,
            'created_at' => '2026-12-01 10:00:00',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.orders.index', [
            'status' => 'preparing',
            'delivery_method' => Order::DELIVERY_HOME,
            'date_from' => '2026-12-08',
            'date_to' => '2026-12-12',
        ]));

        $response->assertOk();
        $response->assertSee($matching->reference);
        $response->assertDontSee($wrongStatus->reference);
        $response->assertDontSee($wrongDelivery->reference);
        $response->assertDontSee($outsideDate->reference);
    }

    public function test_orders_index_combines_all_filters_and_preserves_query_string_in_pagination(): void
    {
        $admin = $this->makeAdmin();

        for ($i = 1; $i <= 16; $i++) {
            $this->makeOrder([
                'customer_name' => sprintf('Combinado %02d', $i),
                'status' => Order::STATUS_VALIDATING,
                'delivery_method' => Order::DELIVERY_STORE_PICKUP,
                'created_at' => now()->subDays(2)->addMinutes($i),
            ]);
        }

        $this->makeOrder([
            'customer_name' => 'No Coincide',
            'status' => Order::STATUS_CANCELED,
            'delivery_method' => Order::DELIVERY_HOME,
            'created_at' => now()->subDays(2),
        ]);

        $query = [
            'q' => 'Combinado',
            'status' => Order::STATUS_VALIDATING,
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'date_from' => now()->subDays(3)->format('Y-m-d'),
            'date_to' => now()->format('Y-m-d'),
        ];

        $response = $this->actingAs($admin)->get(route('admin.orders.index', $query));

        $response->assertOk();
        $response->assertSee('Combinado 16');
        $response->assertDontSee('Combinado 01');
        $response->assertDontSee('No Coincide');
        $response->assertSee('status=validating', false);
        $response->assertSee('delivery_method=store_pickup', false);
        $response->assertSee('q=Combinado', false);
        $response->assertSee('page=2', false);

        $pageTwo = $this->actingAs($admin)->get(route('admin.orders.index', array_merge($query, ['page' => 2])));

        $pageTwo->assertOk();
        $pageTwo->assertSee('Combinado 01');
        $pageTwo->assertDontSee('Combinado 16');
    }

    public function test_orders_index_shows_filtered_empty_state_when_no_matches_found(): void
    {
        $admin = $this->makeAdmin();
        $this->makeOrder(['customer_name' => 'Pedido Existente']);

        $response = $this->actingAs($admin)->get(route('admin.orders.index', [
            'q' => 'InexistenteXYZ',
        ]));

        $response->assertOk();
        $response->assertSee('No se encontraron pedidos con los filtros aplicados');
        $response->assertSee('Limpiar filtros');
        $response->assertDontSee('No hay pedidos registrados');
    }

    public function test_orders_index_validates_invalid_filters(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->from(route('admin.orders.index'))
            ->get(route('admin.orders.index', [
                'status' => 'invalid_status',
                'delivery_method' => 'drone',
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-10',
                'q' => str_repeat('a', 101),
            ]))
            ->assertRedirect(route('admin.orders.index'))
            ->assertSessionHasErrors(['status', 'delivery_method', 'date_to', 'q']);
    }

    public function test_orders_index_still_renders_after_a_filter_is_sent_as_a_list(): void
    {
        $this->actingAs($this->makeAdmin());
        $index = route('admin.orders.index');

        foreach (['q', 'date_from', 'date_to', 'status', 'delivery_method'] as $filter) {
            $this->from($index)
                ->get(route('admin.orders.index', [$filter => ['x']]))
                ->assertRedirect($index)
                ->assertSessionHasErrors($filter);

            $this->get($index)->assertOk()->assertSee('is-invalid', false);
        }
    }

    public function test_orders_index_keeps_the_rejected_text_filters(): void
    {
        $index = route('admin.orders.index');

        $this->actingAs($this->makeAdmin())
            ->from($index)
            ->get(route('admin.orders.index', ['q' => 'Cliente', 'date_from' => '2026-12-20', 'date_to' => '2026-12-10']))
            ->assertRedirect($index);

        $this->get($index)
            ->assertOk()
            ->assertSee('value="Cliente"', false)
            ->assertSee('value="2026-12-20"', false)
            ->assertSee('value="2026-12-10"', false);
    }

    private function makeAdmin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(array $overrides = []): Order
    {
        $createdAt = $overrides['created_at'] ?? null;
        unset($overrides['created_at']);

        $order = Order::query()->create(array_merge([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Demo',
            'customer_email' => 'cliente@example.com',
            'customer_phone' => '0999999999',
            'customer_identification' => '0912345678',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '25.00',
            'shipping_cost' => '0.00',
            'total' => '25.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ], $overrides));

        if ($createdAt !== null) {
            Order::query()->whereKey($order->getKey())->update([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $order->refresh();
        }

        return $order;
    }
}
