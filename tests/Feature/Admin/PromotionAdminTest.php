<?php

namespace Tests\Feature\Admin;

use App\Models\Order;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PromotionAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_admins_can_manage_coupons(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'ORIGINAL']);
        $requests = [
            ['get', route('admin.promotions.index'), []],
            ['get', route('admin.promotions.create'), []],
            ['post', route('admin.promotions.store'), $this->payload()],
            ['get', route('admin.promotions.edit', $promotion), []],
            ['put', route('admin.promotions.update', $promotion), $this->payload()],
            ['patch', route('admin.promotions.status', $promotion), ['is_active' => '0']],
        ];

        foreach ($requests as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect(route('login'));
        }

        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs(User::factory()->create())->{$method}($url, $data)->assertForbidden();
            $this->actingAs(User::factory()->admin()->inactive()->create())->{$method}($url, $data)->assertRedirect(route('login'));
        }

        $this->assertSame(['ORIGINAL'], Promotion::query()->pluck('code')->all());
        $this->assertTrue($promotion->fresh()->is_active);
    }

    public function test_index_shows_type_value_validity_and_maximum_uses(): void
    {
        Promotion::factory()->create([
            'code' => 'VERANO', 'type' => 'percentage', 'value' => '12.50', 'max_uses' => 40,
            'starts_at' => '2026-12-01 08:00:00', 'ends_at' => '2026-12-31 23:59:00',
        ]);
        Promotion::factory()->create(['code' => 'FIJO', 'type' => 'fixed', 'value' => '5.00', 'is_active' => false]);

        $this->asAdmin()->get(route('admin.promotions.index'))
            ->assertOk()
            ->assertSeeInOrder([
                'FIJO', 'Valor fijo', '$ 5.00', 'Sin límite de fechas', 'Sin límite', 'Inactivo', 'Activar',
                'VERANO', 'Porcentaje', '12.50 %', 'Desde 01/12/2026 08:00', 'Hasta 31/12/2026 23:59', '40', 'Activo', 'Desactivar',
            ])
            ->assertSee('<a class="nav-link active" href="'.route('admin.promotions.index').'"', false)
            ->assertDontSee('value="DELETE"', false);
    }

    public function test_index_has_an_empty_state_and_paginates(): void
    {
        $this->asAdmin()->get(route('admin.promotions.index'))->assertOk()->assertSee('No hay cupones registrados');

        Promotion::factory()->count(16)->create();

        $this->assertCount(15, $this->get(route('admin.promotions.index'))->viewData('promotions')->items());
        $this->assertCount(1, $this->get(route('admin.promotions.index', ['page' => 2]))->viewData('promotions')->items());
    }

    public function test_admin_creates_a_coupon_with_every_field(): void
    {
        $this->asAdmin()->get(route('admin.promotions.create'))->assertOk()->assertSee('Crear cupón');

        $this->store([
            'code' => ' verano-10 ', 'type' => 'percentage', 'value' => '10.5', 'max_uses' => '100',
            'starts_at' => '2026-12-01T08:00', 'ends_at' => '2026-12-31T23:59',
        ])->assertRedirect(route('admin.promotions.index'))->assertSessionHas('success');

        $promotion = Promotion::query()->sole();
        $this->assertSame(['VERANO-10', 'percentage', '10.50', 100], [$promotion->code, $promotion->type, $promotion->value, $promotion->max_uses]);
        $this->assertSame('2026-12-01 08:00:00', $promotion->starts_at->toDateTimeString());
        $this->assertSame('2026-12-31 23:59:00', $promotion->ends_at->toDateTimeString());
        $this->assertTrue($promotion->is_active);
    }

    public function test_dates_and_maximum_uses_are_optional(): void
    {
        $this->asAdmin();
        $this->store(['starts_at' => '', 'ends_at' => '', 'max_uses' => ''])->assertSessionHasNoErrors();
        $this->store(['code' => 'SOLO-FIN', 'ends_at' => '2026-12-31T23:59'])->assertSessionHasNoErrors();
        $this->store(['code' => 'SOLO-INICIO', 'starts_at' => '2026-12-31T23:59'])->assertSessionHasNoErrors();

        $promotion = Promotion::query()->where('code', 'CUPON')->sole();
        $this->assertNull($promotion->starts_at);
        $this->assertNull($promotion->ends_at);
        $this->assertNull($promotion->max_uses);
        $this->assertSame(3, Promotion::query()->count());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('acceptedValues')]
    public function test_limit_values_are_accepted(array $data): void
    {
        $this->asAdmin();
        $this->store($data)->assertSessionHasNoErrors();

        $this->assertSame($data['value'], Promotion::query()->sole()->value);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function acceptedValues(): array
    {
        return [
            'porcentaje mínimo' => [['type' => 'percentage', 'value' => '0.01']],
            'porcentaje máximo' => [['type' => 'percentage', 'value' => '99.99']],
            'fijo mínimo' => [['type' => 'fixed', 'value' => '0.01']],
            'fijo mayor que cien' => [['type' => 'fixed', 'value' => '150.00']],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('invalidData')]
    public function test_invalid_data_is_rejected_when_creating_and_editing(string $field, array $data): void
    {
        $promotion = Promotion::factory()->create(['code' => 'ORIGINAL']);
        $this->asAdmin();

        $forms = [
            [route('admin.promotions.create'), fn (): TestResponse => $this->post(route('admin.promotions.store'), $this->payload($data))],
            [route('admin.promotions.edit', $promotion), fn (): TestResponse => $this->put(route('admin.promotions.update', $promotion), $this->payload($data))],
        ];

        foreach ($forms as [$form, $submit]) {
            $this->from($form);
            $submit()->assertRedirect($form)->assertSessionHasErrors($field);
            $this->get($form)->assertOk()->assertSee('is-invalid', false)->assertDontSee('validation.');
        }

        $this->assertSame(1, Promotion::query()->count());
        $this->assertEquals($promotion->fresh()->getAttributes(), Promotion::query()->sole()->getAttributes());
        $this->assertSame('ORIGINAL', $promotion->fresh()->code);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function invalidData(): array
    {
        return [
            'sin código' => ['code', ['code' => '  ']],
            'código largo' => ['code', ['code' => str_repeat('A', 51)]],
            'código con espacios' => ['code', ['code' => 'DOS PALABRAS']],
            'código como lista' => ['code', ['code' => ['x']]],
            'tipo desconocido' => ['type', ['type' => 'envio_gratis']],
            'tipo como lista' => ['type', ['type' => ['fixed']]],
            'sin valor' => ['value', ['value' => '']],
            'valor como lista' => ['value', ['value' => ['5']]],
            'porcentaje cero' => ['value', ['type' => 'percentage', 'value' => '0']],
            'porcentaje cien' => ['value', ['type' => 'percentage', 'value' => '100']],
            'porcentaje negativo' => ['value', ['type' => 'percentage', 'value' => '-1']],
            'tres decimales' => ['value', ['type' => 'percentage', 'value' => '10.001']],
            'fijo cero' => ['value', ['type' => 'fixed', 'value' => '0.00']],
            'fijo negativo' => ['value', ['type' => 'fixed', 'value' => '-5']],
            'fijo fuera de rango' => ['value', ['type' => 'fixed', 'value' => '100000000']],
            'fecha inválida' => ['starts_at', ['starts_at' => '2026-02-31T10:00']],
            'fecha como lista' => ['ends_at', ['ends_at' => ['x']]],
            'fin igual al inicio' => ['ends_at', ['starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T10:00']],
            'cero usos' => ['max_uses', ['max_uses' => '0']],
            'usos decimales' => ['max_uses', ['max_uses' => '1.5']],
            'usos fuera de rango' => ['max_uses', ['max_uses' => '4294967296']],
            'usos como lista' => ['max_uses', ['max_uses' => ['1']]],
        ];
    }

    public function test_codes_are_unique_whatever_their_letter_case(): void
    {
        Promotion::factory()->create(['code' => 'VERANO']);
        $other = Promotion::factory()->create(['code' => 'OTRO']);
        $this->asAdmin();

        $this->store(['code' => ' verano '])->assertSessionHasErrors(['code' => 'Ya existe un cupón con ese código.']);
        $this->put(route('admin.promotions.update', $other), $this->payload(['code' => 'Verano']))->assertSessionHasErrors('code');

        $this->assertSame(2, Promotion::query()->count());
        $this->assertSame('OTRO', $other->fresh()->code);
    }

    public function test_admin_edits_a_coupon_keeping_its_code_and_status(): void
    {
        $promotion = Promotion::factory()->create([
            'code' => 'VERANO', 'starts_at' => '2026-12-01 08:00:00', 'ends_at' => '2026-12-31 23:59:00', 'max_uses' => 5, 'is_active' => false,
        ]);

        $this->asAdmin()->get(route('admin.promotions.edit', $promotion))
            ->assertOk()
            ->assertSee('value="VERANO"', false)
            ->assertSee('value="2026-12-01T08:00"', false)
            ->assertSee('value="2026-12-31T23:59"', false);

        $this->put(route('admin.promotions.update', $promotion), $this->payload([
            'code' => 'VERANO', 'type' => 'fixed', 'value' => '7.25', 'is_active' => '1',
        ]))->assertRedirect(route('admin.promotions.index'))->assertSessionHas('success');

        $promotion->refresh();
        $this->assertSame(['VERANO', 'fixed', '7.25'], [$promotion->code, $promotion->type, $promotion->value]);
        $this->assertNull($promotion->starts_at);
        $this->assertNull($promotion->ends_at);
        $this->assertNull($promotion->max_uses);
        $this->assertFalse($promotion->is_active);
    }

    public function test_rejected_form_keeps_what_was_written_even_if_it_was_cleared(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO', 'max_uses' => 77]);
        $form = route('admin.promotions.edit', $promotion);

        $this->asAdmin()->from($form)
            ->put(route('admin.promotions.update', $promotion), $this->payload(['code' => 'NUEVO', 'value' => '0', 'max_uses' => '']))
            ->assertRedirect($form);

        $this->get($form)->assertSee('value="NUEVO"', false)->assertDontSee('value="77"', false);
    }

    public function test_admin_deactivates_and_activates_a_coupon(): void
    {
        $promotion = Promotion::factory()->create();
        $url = route('admin.promotions.status', $promotion);
        $this->asAdmin();

        $this->patch($url, ['is_active' => '0', 'code' => 'HACK'])->assertRedirect(route('admin.promotions.index'))->assertSessionHas('success');
        $this->assertFalse($promotion->fresh()->is_active);
        $this->patch($url, ['is_active' => '1'])->assertSessionHas('success');
        $this->assertTrue($promotion->fresh()->is_active);
        $this->patch($url, ['is_active' => 'quizás'])->assertSessionHasErrors('is_active');
        $this->patch($url)->assertSessionHasErrors('is_active');
        $this->assertTrue($promotion->fresh()->is_active);
        $this->assertSame($promotion->code, $promotion->fresh()->code);
    }

    public function test_coupons_cannot_be_deleted_and_editing_a_used_one_keeps_its_orders(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'USADO']);
        $order = Order::query()->create([
            'promotion_id' => $promotion->id, 'coupon_code' => 'USADO', 'discount_amount' => '2.00',
            'reference' => (string) Str::ulid(), 'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente', 'customer_email' => 'cliente@example.com', 'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP, 'subtotal' => '20.00', 'shipping_cost' => '0.00', 'total' => '18.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);

        $this->asAdmin()->delete(route('admin.promotions.update', $promotion))->assertMethodNotAllowed();
        $this->assertNull(Route::getRoutes()->getByName('admin.promotions.destroy'));

        $this->put(route('admin.promotions.update', $promotion), $this->payload(['code' => 'RENOMBRADO']))->assertSessionHasNoErrors();
        $this->assertSame(['USADO', '2.00', '18.00'], [$order->fresh()->coupon_code, $order->fresh()->discount_amount, $order->fresh()->total]);
    }

    public function test_unknown_coupons_are_not_found(): void
    {
        $this->asAdmin()->get(route('admin.promotions.edit', 999))->assertNotFound();
        $this->put(route('admin.promotions.update', 999), $this->payload())->assertNotFound();
        $this->patch(route('admin.promotions.status', 999), ['is_active' => '0'])->assertNotFound();
    }

    private function asAdmin(): self
    {
        return $this->actingAs(User::factory()->admin()->create());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function store(array $data): TestResponse
    {
        return $this->post(route('admin.promotions.store'), $this->payload($data));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function payload(array $data = []): array
    {
        return ['code' => 'CUPON', 'type' => 'fixed', 'value' => '5.00', ...$data];
    }
}
