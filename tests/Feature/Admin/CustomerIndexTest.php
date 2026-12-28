<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_admins_can_access_the_customers_index(): void
    {
        $url = route('admin.customers.index');

        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs(User::factory()->admin()->inactive()->create())->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->makeAdmin())->get($url)->assertOk();
    }

    public function test_index_shows_the_contact_data_of_guest_and_account_buyers(): void
    {
        $account = User::factory()->create(['name' => 'Usuario Con Cuenta']);
        $staffWithoutOrders = User::factory()->create(['email' => 'interno@example.com']);
        $this->makeOrder(['customer_name' => 'Ana Invitada', 'customer_email' => 'ana@example.com', 'customer_phone' => '0991111111']);
        $this->makeOrder(['customer_name' => 'Luis Comprador', 'customer_email' => 'luis@example.com', 'customer_phone' => '0992222222', 'user_id' => $account->id]);

        $this->actingAs($this->makeAdmin())
            ->get(route('admin.customers.index'))
            ->assertOk()
            ->assertSeeInOrder(['Luis Comprador', 'luis@example.com', '0992222222', 'Ana Invitada', 'ana@example.com', '0991111111'])
            ->assertDontSee($staffWithoutOrders->email)
            ->assertDontSee('Usuario Con Cuenta')
            ->assertDontSee('Invitado')
            ->assertDontSee('Con cuenta');
    }

    public function test_orders_with_the_same_email_are_one_customer_with_the_latest_data(): void
    {
        $this->makeOrder(['customer_name' => 'Nombre Antiguo', 'customer_email' => 'Ana@Example.com', 'customer_phone' => '0991111111']);
        $this->makeOrder(['customer_name' => 'Otro Cliente', 'customer_email' => 'otro@example.com']);
        $latest = $this->makeOrder(['customer_name' => 'Nombre Actual', 'customer_email' => 'ana@example.com', 'customer_phone' => '0993333333']);

        $response = $this->actingAs($this->makeAdmin())->get(route('admin.customers.index'))->assertOk();

        $this->assertSame(2, $response->viewData('customers')->total());
        $this->assertSame($latest->id, $response->viewData('customers')->first()->id);
        $response->assertSee('0993333333')->assertDontSee('Nombre Antiguo')->assertDontSee('0991111111');
    }

    public function test_buyers_are_listed_whatever_the_status_of_their_order(): void
    {
        $statuses = [
            Order::STATUS_PENDING_PAYMENT, Order::STATUS_VALIDATING, Order::STATUS_PAID, Order::STATUS_APPROVED,
            Order::STATUS_PREPARING, Order::STATUS_SHIPPED, Order::STATUS_DELIVERED, Order::STATUS_CANCELED,
        ];

        foreach ($statuses as $status) {
            $this->makeOrder(['customer_email' => "{$status}@example.com", 'status' => $status]);
        }

        $response = $this->actingAs($this->makeAdmin())->get(route('admin.customers.index'));

        foreach ($statuses as $status) {
            $response->assertSee("{$status}@example.com");
        }
    }

    public function test_index_paginates_fifteen_customers_with_a_constant_number_of_queries(): void
    {
        $this->actingAs($this->makeAdmin());
        $queries = [];

        foreach ([1, 15] as $newCustomers) {
            foreach (range(1, $newCustomers) as $number) {
                $this->makeOrder();
            }

            DB::enableQueryLog();
            $response = $this->get(route('admin.customers.index'))->assertOk();
            $queries[] = count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'orders')));
            DB::flushQueryLog();
            DB::disableQueryLog();
        }

        $this->assertSame($queries[0], $queries[1]);
        $this->assertCount(15, $response->viewData('customers')->items());
        $this->assertSame(16, $response->viewData('customers')->total());
        $this->assertCount(1, $this->get(route('admin.customers.index', ['page' => 2]))->viewData('customers')->items());
    }

    public function test_index_shows_an_empty_state(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('admin.customers.index'))
            ->assertOk()
            ->assertSee('Todavía no hay clientes')
            ->assertDontSee('<table', false);
    }

    public function test_customer_data_is_escaped(): void
    {
        $this->makeOrder(['customer_name' => '<script>alert(1)</script>']);

        $this->actingAs($this->makeAdmin())
            ->get(route('admin.customers.index'))
            ->assertSee('<script>alert(1)</script>')
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_sidebar_links_to_the_customers_index(): void
    {
        $this->actingAs($this->makeAdmin())
            ->get(route('admin.customers.index'))
            ->assertSee('<a class="nav-link active" href="'.route('admin.customers.index').'"', false);
    }

    public function test_customers_are_read_only(): void
    {
        $routes = collect(Route::getRoutes())->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'admin.customers.'));

        $this->assertSame(['admin.customers.index'], $routes->map->getName()->values()->all());
        $this->assertSame(['GET', 'HEAD'], $routes->first()->methods());
        $this->assertSame(['web', 'auth', 'active', 'admin'], $routes->first()->gatherMiddleware());
    }

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        $reference = (string) Str::ulid();

        return Order::query()->create([
            'reference' => $reference,
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente de Prueba',
            'customer_email' => Str::lower($reference).'@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '10.00',
            'shipping_cost' => '0.00',
            'total' => '10.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
            ...$attributes,
        ]);
    }
}
