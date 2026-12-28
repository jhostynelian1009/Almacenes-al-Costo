<?php

namespace Tests\Feature;

use App\Jobs\SendOrderRecoveryCode;
use App\Mail\OrderRecoveryCodeMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderRecoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GuestOrderRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const INVALID_CODE = 'El código no es válido o ya venció.';

    protected function setUp(): void
    {
        parent::setUp();

        // Any real transport: Mail::fake() intercepts it before sending.
        config(['mail.default' => 'smtp']);
        Mail::fake();
    }

    public function test_guest_recovers_an_order_after_losing_the_session(): void
    {
        $order = $this->checkout();
        $this->flushSession();
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();

        $this->requestCode(' '.Str::lower($order->reference).' ')
            ->assertRedirect(route('orders.recovery.code'))
            ->assertSessionHasNoErrors();
        Mail::assertSent(OrderRecoveryCodeMail::class, fn (OrderRecoveryCodeMail $mail): bool => $mail->hasTo($order->customer_email));

        // Requesting the code is not enough.
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();

        $sessionId = session()->getId();
        $code = $this->sentCode();
        $this->assertMatchesRegularExpression('/\A\d{8}\z/', $code);
        $this->submitCode(substr($code, 0, 4).' '.substr($code, 4))
            ->assertRedirect(route('orders.confirmation', $order->reference));

        $this->assertNotSame($sessionId, session()->getId());
        $this->get(route('orders.confirmation', $order->reference))->assertOk()->assertSee($order->customer_email);
        $this->get(route('orders.payment.show', $order->reference))->assertOk();
    }

    public function test_only_the_recovered_order_is_opened(): void
    {
        $recovered = $this->makeOrder();
        $sameCustomer = $this->makeOrder();
        $registered = $this->makeOrder(['user_id' => User::factory()->create()->id]);

        $this->requestCode($recovered->reference);
        $this->submitCode($this->sentCode())->assertRedirect(route('orders.confirmation', $recovered->reference));

        $this->get(route('orders.confirmation', $recovered->reference))->assertOk();

        foreach ([$sameCustomer, $registered] as $order) {
            $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
            $this->get(route('orders.payment.show', $order->reference))->assertNotFound();
            $this->post(route('orders.payment.process', $order->reference), ['payment_method' => 'transfer'])->assertNotFound();
        }
    }

    public function test_wrong_code_is_rejected_and_the_right_one_still_works(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $code = $this->sentCode();

        $this->assertInvalid($this->submitCode($this->wrong($code)));
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
        $this->submitCode($code)->assertRedirect(route('orders.confirmation', $order->reference));
    }

    public function test_code_expires_after_ten_minutes(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $code = $this->sentCode();

        $this->travel(601)->seconds();

        $this->assertInvalid($this->submitCode($code));
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
    }

    public function test_code_is_valid_just_before_the_limit(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $this->travel(590)->seconds();

        $this->submitCode($this->sentCode())->assertRedirect(route('orders.confirmation', $order->reference));
    }

    public function test_code_cannot_be_reused(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $code = $this->sentCode();
        $recovery = session(OrderRecoveryService::SESSION_KEY);
        $this->submitCode($code)->assertRedirect(route('orders.confirmation', $order->reference));

        $this->flushSession();
        $this->withSession([OrderRecoveryService::SESSION_KEY => $recovery]);

        $this->assertInvalid($this->submitCode($code));
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
    }

    public function test_a_new_request_invalidates_the_previous_code(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $first = $this->sentCode();
        $this->requestCode($order->reference);
        $second = $this->sentCode();
        $this->assertNotSame($first, $second);

        $this->assertInvalid($this->submitCode($first));
        $this->submitCode($second)->assertRedirect(route('orders.confirmation', $order->reference));
    }

    public function test_code_only_works_in_the_session_that_requested_it(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $code = $this->sentCode();

        $this->flushSession();
        $this->submitCode($code)->assertRedirect(route('orders.recovery.create'));

        $other = $this->makeOrder();
        $this->requestCode($other->reference);
        $this->assertInvalid($this->submitCode($code));
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
    }

    public function test_the_fifth_wrong_attempt_blocks_even_the_right_code(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $code = $this->sentCode();

        foreach (range(1, 5) as $attempt) {
            $this->assertInvalid($this->submitCode($this->wrong($code)));
        }

        $this->assertInvalid($this->submitCode($code));
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
    }

    public function test_requests_are_limited_by_reference_across_sessions_and_addresses(): void
    {
        foreach ([$this->makeOrder()->reference, (string) Str::ulid()] as $reference) {
            foreach (range(1, 3) as $attempt) {
                $this->flushSession();
                $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$attempt}"]);
                $this->requestCode($reference)->assertSessionHasNoErrors();
            }

            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9']);
            $this->requestCode($reference)->assertSessionHasErrors('reference');
        }

        Mail::assertSentCount(3);
    }

    public function test_requests_are_limited_by_address(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->requestCode((string) Str::ulid())->assertSessionHasNoErrors();
        }

        $order = $this->makeOrder();
        $this->requestCode($order->reference)->assertSessionHasErrors('reference');
        Mail::assertNothingSent();

        $this->travel(61)->minutes();
        $this->requestCode($order->reference)->assertSessionHasNoErrors();
        Mail::assertSentCount(1);
    }

    #[DataProvider('unrecoverableOrders')]
    public function test_unrecoverable_orders_answer_like_a_recoverable_one(string $case): void
    {
        $responses = [];

        foreach (['recoverable', $case] as $kind) {
            $this->flushSession();
            $order = $this->makeOrder($kind === 'registered' ? ['user_id' => User::factory()->create()->id] : []);
            $reference = $kind === 'unknown' ? (string) Str::ulid() : $order->reference;

            $request = $this->requestCode($reference);
            $page = $this->get(route('orders.recovery.code'))->assertOk()->assertDontSee($order->customer_email);
            $answers = [];

            foreach (range(1, 6) as $attempt) {
                $verification = $this->submitCode('00000000');
                $answers[] = [$verification->status(), $verification->headers->get('Location'), session('errors')?->all()];
            }

            $responses[] = [
                $request->status(), $request->headers->get('Location'),
                preg_replace('/(name="(?:_token|csrf-token)"[^>]*(?:value|content)=")[^"]*/', '$1', (string) $page->getContent()),
                $answers,
            ];
        }

        $this->assertSame($responses[0], $responses[1]);
        Mail::assertSentCount(1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unrecoverableOrders(): array
    {
        return ['inexistente' => ['unknown'], 'de una cuenta registrada' => ['registered']];
    }

    public function test_request_does_the_same_work_whether_or_not_the_order_exists(): void
    {
        Queue::fake();
        $order = $this->makeOrder();
        $queries = [];

        foreach ([$order->reference, (string) Str::ulid()] as $reference) {
            DB::enableQueryLog();
            $this->requestCode($reference);
            $queries[] = array_column(DB::getQueryLog(), 'query');
            DB::flushQueryLog();
        }

        $this->assertSame($queries[0], $queries[1]);
        Queue::assertPushed(SendOrderRecoveryCode::class, 2);
    }

    public function test_order_linked_to_an_account_after_the_request_is_not_opened(): void
    {
        $order = $this->makeOrder();
        $this->requestCode($order->reference);
        $order->update(['user_id' => User::factory()->create()->id]);

        $this->assertInvalid($this->submitCode($this->sentCode()));
        $this->get(route('orders.confirmation', $order->reference))->assertNotFound();
    }

    public function test_code_is_never_stored_in_plain_text(): void
    {
        config(['cache.default' => 'database', 'queue.default' => 'database']);
        $order = $this->makeOrder();

        $this->requestCode($order->reference);
        $jobs = json_encode(DB::table('jobs')->get());
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $code = $this->sentCode();
        $cache = json_encode(DB::table('cache')->get());
        $this->assertStringContainsString('order-recovery', (string) $cache);

        foreach ([$jobs, $cache, json_encode(session()->all())] as $stored) {
            $this->assertStringNotContainsString($code, (string) $stored);
        }

        $this->submitCode($code)->assertRedirect(route('orders.confirmation', $order->reference));
    }

    public function test_malformed_input_is_rejected_without_flashing_the_code(): void
    {
        $this->requestCode('123')->assertSessionHasErrors('reference');
        $this->post(route('orders.recovery.store'), ['reference' => ['x']])->assertSessionHasErrors('reference');

        $this->requestCode($this->makeOrder()->reference);
        $this->submitCode('12ab')->assertSessionHasErrors('recovery_code');
        $this->assertNull(session()->getOldInput('recovery_code'));
    }

    #[DataProvider('undeliverableMailers')]
    public function test_recovery_is_unavailable_without_a_real_mailer(string $mailer): void
    {
        config(['mail.default' => $mailer]);

        $this->get(route('orders.recovery.create'))->assertOk()->assertSee('no está disponible');
        $this->requestCode($this->makeOrder()->reference)
            ->assertRedirect(route('orders.recovery.create'))
            ->assertSessionHas('error');

        Mail::assertNothingSent();
        $this->assertNull(session(OrderRecoveryService::SESSION_KEY));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function undeliverableMailers(): array
    {
        return ['log' => ['log'], 'array' => ['array'], 'failover hacia log' => ['failover'], 'inexistente' => ['no-existe']];
    }

    public function test_code_page_requires_a_previous_request(): void
    {
        $this->get(route('orders.recovery.code'))->assertRedirect(route('orders.recovery.create'));
        $this->get(route('home'))->assertSee(route('orders.recovery.create'), false);
    }

    public function test_email_contains_the_code_only_in_the_body(): void
    {
        $mail = new OrderRecoveryCodeMail('12345678', '01ARZ3NDEKTSV4RRFFQ69G5FAV');

        $mail->assertSeeInHtml('12345678');
        $mail->assertSeeInHtml('10 minutos');
        $this->assertStringNotContainsString('12345678', $mail->envelope()->subject);
        $this->assertStringNotContainsString('code=', $mail->render());
    }

    public function test_recovery_routes_carry_no_parameters(): void
    {
        foreach (['create', 'store', 'code', 'verify'] as $name) {
            $this->assertSame([], Route::getRoutes()->getByName("orders.recovery.{$name}")->parameterNames());
        }
    }

    private function requestCode(string $reference): TestResponse
    {
        return $this->from(route('orders.recovery.create'))
            ->post(route('orders.recovery.store'), ['reference' => $reference]);
    }

    private function submitCode(string $code): TestResponse
    {
        return $this->from(route('orders.recovery.code'))
            ->post(route('orders.recovery.verify'), ['recovery_code' => $code]);
    }

    private function assertInvalid(TestResponse $response): void
    {
        $response->assertRedirect(route('orders.recovery.code'))
            ->assertSessionHasErrors(['recovery_code' => self::INVALID_CODE]);
    }

    private function sentCode(): string
    {
        return Mail::sent(OrderRecoveryCodeMail::class)->last()->code;
    }

    private function wrong(string $code): string
    {
        return $code === '11111111' ? '22222222' : '11111111';
    }

    private function checkout(): Order
    {
        $product = Product::factory()->create(['is_active' => true]);
        $product->inventory->update(['stock' => 5]);
        $this->post(route('cart.items.store'), ['product' => $product->slug, 'quantity' => 1]);
        $this->post(route('checkout.review'), [
            'customer_name' => 'Cliente Recuperado',
            'customer_email' => 'recuperado@example.com',
            'customer_phone' => '0991234567',
            'customer_identification' => '0912345678',
            'billing_province' => 'Guayas',
            'billing_city' => 'Guayaquil',
            'billing_address' => 'Calle 1',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
        ])->assertOk();
        $this->post(route('checkout.store'))->assertRedirect();
        $order = Order::query()->latest('id')->firstOrFail();
        $this->get(route('orders.confirmation', $order->reference))->assertOk();

        return $order;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        return Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Recuperado',
            'customer_email' => 'recuperado@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
            ...$attributes,
        ]);
    }
}
