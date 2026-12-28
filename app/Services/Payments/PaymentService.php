<?php

namespace App\Services\Payments;

use App\DTOs\PaymentResponse;
use App\Events\OrderApproved;
use App\Events\PaymentCompleted;
use App\Events\PaymentFailed;
use App\Events\PaymentInitiated;
use App\Exceptions\DatafastOperationException;
use App\Exceptions\PaymentOperationException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Models\WebhookLog;
use App\Payments\DatafastGateway;
use App\Services\OrderStatusHistoryRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentService
{
    private readonly OrderStatusHistoryRecorder $statusHistoryRecorder;

    public function __construct(
        private readonly PaymentFactory $factory,
        ?OrderStatusHistoryRecorder $statusHistoryRecorder = null,
    ) {
        $this->statusHistoryRecorder = $statusHistoryRecorder ?? app(OrderStatusHistoryRecorder::class);
    }

    /**
     * Initialize a payment for an order.
     *
     * Idempotent: returns the existing pending payment if one already exists.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws PaymentOperationException
     */
    public function initialize(
        Order $order,
        string $gateway,
        string $paymentMethod,
        array $options = [],
    ): PaymentResponse {
        if (! $order->isPayable()) {
            throw PaymentOperationException::orderNotPayable();
        }

        if ($gateway === Payment::GATEWAY_DATAFAST || $paymentMethod === Payment::METHOD_CARD) {
            return $this->initializeDatafast($order, $options);
        }

        if ($gateway === Payment::GATEWAY_DEUNA) {
            $this->assertDeunaApiReady();
        }

        $adapter = $this->factory->make($gateway);

        return DB::transaction(function () use ($order, $gateway, $paymentMethod, $options, $adapter): PaymentResponse {
            $order = $this->lockPayableOrder($order);

            // Idempotency: reuse an existing pending payment for this order+method
            $payment = Payment::query()
                ->where('order_id', $order->id)
                ->where('gateway', $gateway)
                ->where('payment_method', $paymentMethod)
                ->where('status', Payment::STATUS_PENDING)
                ->first();

            $isNew = $payment === null;

            if ($isNew) {
                $payment = Payment::query()->create([
                    'order_id' => $order->id,
                    'gateway' => $gateway,
                    'payment_method' => $paymentMethod,
                    'amount' => $order->total,
                    'currency' => 'USD',
                    'status' => Payment::STATUS_PENDING,
                ]);
            }

            // Record the initiation request in transactions
            $this->recordTransaction($payment, PaymentTransaction::EVENT_REQUEST, [
                'gateway' => $gateway,
                'method' => $paymentMethod,
                'order_reference' => $order->reference,
                'amount' => (string) $order->total,
            ]);

            $response = $adapter->initializePayment($order, $options);

            // Record the response
            $this->recordTransaction($payment, PaymentTransaction::EVENT_RESPONSE, [
                'status' => $response->status,
                'transaction_id' => $response->transactionId,
                'has_redirect' => $response->redirectUrl !== null,
                'payload_summary' => $this->sanitizedPayload($response->payload),
            ]);

            // Persist provider reference if available
            if ($response->transactionId !== null) {
                $payment->update(['transaction_id' => $response->transactionId]);
            }

            // Only dispatch PaymentInitiated for new payments (idempotency)
            if ($isNew) {
                event(new PaymentInitiated($order, $payment));
            }

            Log::info('Payment initialized', [
                'order_reference' => $order->reference,
                'payment_id' => $payment->id,
                'gateway' => $gateway,
                'method' => $paymentMethod,
                'has_redirect' => $response->redirectUrl !== null,
                'is_new' => $isNew,
            ]);

            return $response;
        });
    }

    /**
     * @return array{enabled: bool, ready: bool, message: string, missing_configuration: list<string>}
     */
    public function datafastReadiness(Order $order): array
    {
        /** @var array<string, mixed> $config */
        $config = config('payment.datafast', []);

        return (new DatafastRequestBuilder($config))->readiness($order);
    }

    /**
     * @return array{checkoutId: string, widgetScriptUrl: string, brands: string, orderReference: string, paymentReference: string}
     */
    public function datafastWidgetData(Order $order, string $paymentReference): array
    {
        $gateway = $this->datafastGateway();
        $payment = $this->findDatafastPayment($order, $paymentReference);
        $checkoutId = $this->datafastStoredCheckoutId($payment);

        if ($checkoutId === null) {
            throw DatafastOperationException::verificationFailed();
        }

        return [
            'checkoutId' => $checkoutId,
            'widgetScriptUrl' => $gateway->widgetScriptUrl($checkoutId),
            'brands' => $gateway->brands(),
            'orderReference' => $order->reference,
            'paymentReference' => $paymentReference,
        ];
    }

    public function handleDatafastResult(
        Order $order,
        string $paymentReference,
        string $resourcePath,
    ): PaymentResponse {
        $gateway = $this->datafastGateway();
        $payment = $this->findDatafastPayment($order, $paymentReference);

        if ($payment->isTerminal()) {
            return new PaymentResponse(
                status: $payment->status,
                transactionId: $payment->transaction_id,
                message: $payment->isCompleted()
                    ? 'Este pago con tarjeta ya fue confirmado.'
                    : 'Este pago con tarjeta ya fue cerrado.',
                payload: [
                    'gateway' => 'datafast',
                    'result_code' => $payment->gateway_response_code,
                    'idempotent_reuse' => true,
                ],
            );
        }

        try {
            $result = $gateway->verifyPaymentResult($payment, $resourcePath);
        } catch (DatafastOperationException $exception) {
            $this->recordTransaction($payment, PaymentTransaction::EVENT_ERROR, [
                'gateway' => 'datafast',
                'payment_reference' => $paymentReference,
                'failure_category' => 'result_verification',
            ]);

            throw $exception;
        }

        $response = match ($result->status) {
            'completed' => PaymentResponse::completed(
                transactionId: $result->merchantTransactionId,
                message: 'Pago con tarjeta confirmado.',
                payload: $result->payload,
            ),
            'failed' => PaymentResponse::failed(
                message: 'Pago con tarjeta rechazado por Datafast.',
                payload: $result->payload,
            ),
            default => PaymentResponse::pending(
                transactionId: $result->merchantTransactionId,
                message: 'Tu pago con tarjeta está siendo verificado.',
                payload: $result->payload,
            ),
        };

        $this->recordTransaction($payment, PaymentTransaction::EVENT_CALLBACK, [
            'gateway' => 'datafast',
            'payment_reference' => $paymentReference,
            'resource_path_hash' => hash('sha256', $resourcePath),
            'response_status' => $response->status,
            'provider_result_code' => $result->resultCode,
        ]);

        $this->applyDatafastResult($payment, $response);

        return $response;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function initializeDatafast(Order $order, array $options = []): PaymentResponse
    {
        $adapter = $this->datafastGateway();
        $readiness = $adapter->readiness($order);

        if (! $readiness['ready']) {
            if ($readiness['missing_configuration'] !== []) {
                Log::warning('Datafast initialization blocked by configuration', [
                    'gateway' => 'datafast',
                    'order_reference' => $order->reference,
                    'missing_configuration' => $readiness['missing_configuration'],
                ]);

                throw DatafastOperationException::configurationIncomplete($readiness['missing_configuration']);
            }

            throw DatafastOperationException::orderNotReady($readiness['message']);
        }

        $payment = DB::transaction(function () use ($order): Payment {
            $order = $this->lockPayableOrder($order);

            $payment = Payment::query()
                ->where('order_id', $order->id)
                ->where('gateway', Payment::GATEWAY_DATAFAST)
                ->where('payment_method', Payment::METHOD_CARD)
                ->where('status', Payment::STATUS_PENDING)
                ->first();

            $isNew = $payment === null;

            if ($isNew) {
                $payment = Payment::query()->create([
                    'order_id' => $order->id,
                    'gateway' => Payment::GATEWAY_DATAFAST,
                    'payment_method' => Payment::METHOD_CARD,
                    'amount' => $order->total,
                    'currency' => 'USD',
                    'status' => Payment::STATUS_PENDING,
                    'transaction_id' => $this->newDatafastPaymentReference(),
                ]);
            } elseif ($payment->transaction_id === null || $payment->transaction_id === '') {
                $payment->update(['transaction_id' => $this->newDatafastPaymentReference()]);
            }

            if ($isNew) {
                event(new PaymentInitiated($order, $payment));
            }

            return $payment->refresh();
        });

        $existingCheckoutId = $this->datafastStoredCheckoutId($payment);

        $this->recordTransaction($payment, PaymentTransaction::EVENT_REQUEST, [
            'gateway' => 'datafast',
            'method' => Payment::METHOD_CARD,
            'order_reference' => $order->reference,
            'payment_reference' => $payment->transaction_id,
            'amount' => (string) $order->total,
            'currency' => 'USD',
            'has_existing_checkout' => $existingCheckoutId !== null,
        ]);

        try {
            $response = $adapter->initializePayment($order->loadMissing('items'), array_merge($options, [
                'payment_reference' => $payment->transaction_id,
                'existing_checkout_id' => $existingCheckoutId,
                'shopper_result_url' => route('orders.payment.datafast.result', [
                    'orderReference' => $order->reference,
                    'paymentReference' => $payment->transaction_id,
                ]),
            ]));
        } catch (PaymentOperationException $exception) {
            $this->recordTransaction($payment, PaymentTransaction::EVENT_ERROR, [
                'gateway' => 'datafast',
                'payment_reference' => $payment->transaction_id,
                'failure_category' => 'checkout_initialization',
            ]);

            throw $exception;
        }

        $this->recordTransaction($payment, PaymentTransaction::EVENT_RESPONSE, [
            'gateway' => 'datafast',
            'status' => $response->status,
            'payment_reference' => $payment->transaction_id,
            'checkout_id' => $response->payload['checkout_id'] ?? null,
            'provider_result_code' => $response->payload['result_code'] ?? null,
            'has_redirect' => false,
        ]);

        // The provider call runs without locks: the order may have left pending_payment meanwhile.
        DB::transaction(function () use ($order, $payment, $response): void {
            $this->lockPayableOrder($order);

            if (isset($response->payload['result_code']) && is_string($response->payload['result_code'])) {
                $payment->update(['gateway_response_code' => $response->payload['result_code']]);
            }
        });

        Log::info('Datafast payment initialized', [
            'gateway' => 'datafast',
            'order_reference' => $order->reference,
            'payment_reference' => $payment->transaction_id,
            'has_existing_checkout' => $existingCheckoutId !== null,
        ]);

        return $response;
    }

    /**
     * Handle a provider webhook notification.
     * Validates signature, enforces idempotency, updates payment and order state.
     *
     * @throws PaymentOperationException on invalid signature
     */
    public function handleWebhook(Request $request, string $gateway): PaymentResponse
    {
        $adapter = $this->factory->makeForWebhook($gateway);

        // 1. Read raw body BEFORE any parsing
        $rawBody = $request->getContent();

        // 2. Validate signature
        if (! $adapter->validateSignature($request)) {
            Log::warning('Webhook signature validation failed', [
                'gateway' => $gateway,
                'ip' => $request->ip(),
            ]);

            throw PaymentOperationException::invalidSignature();
        }

        $payload = $request->json()->all();

        // 3. Validate timestamp (5 minute tolerance)
        $eventTimestamp = $payload['created_at'] ?? $payload['timestamp'] ?? null;
        if ($eventTimestamp !== null) {
            $ts = is_numeric($eventTimestamp) ? (int) $eventTimestamp : strtotime((string) $eventTimestamp);
            if ($ts !== false && abs(time() - $ts) > 300) {
                Log::info('Webhook timestamp expired (replay protection)', [
                    'gateway' => $gateway,
                    'event_timestamp' => $eventTimestamp,
                ]);

                return PaymentResponse::pending(message: 'Evento descartado: timestamp expirado.');
            }
        }

        // 4. Extract event_id for idempotency
        $eventId = (string) ($payload['id'] ?? $payload['event_id'] ?? md5($rawBody));
        $eventType = (string) ($payload['type'] ?? $payload['event_type'] ?? 'unknown');

        // 5. Check for duplicate event
        $existingLog = WebhookLog::query()
            ->where('event_id', $eventId)
            ->first();

        if ($existingLog !== null && $existingLog->processed) {
            Log::info('Webhook duplicate event ignored (idempotency)', [
                'gateway' => $gateway,
                'event_id' => $eventId,
            ]);

            return PaymentResponse::pending(message: 'Evento ya procesado.');
        }

        // 6. Insert or reuse webhook log (unprocessed)
        if ($existingLog === null) {
            $existingLog = WebhookLog::query()->create([
                'gateway' => $gateway,
                'event_type' => $eventType,
                'event_id' => $eventId,
                'payload' => $this->sanitizedPayload($payload),
                'signature_verified' => true,
                'processed' => false,
            ]);
        }

        // 7. Parse the provider response
        $response = $adapter->handleWebhook($request);

        // 8. Find the associated payment
        $orderReference = $payload['order_id'] ?? $payload['order_reference'] ?? $payload['metadata']['order_reference'] ?? null;

        $payment = null;
        if ($orderReference !== null) {
            $order = Order::query()->where('reference', $orderReference)->first();
            if ($order !== null) {
                $payment = $order->payments()->where('status', '!=', Payment::STATUS_COMPLETED)->first()
                    ?? $order->payments()->latest()->first();
            }
        }

        if ($payment !== null) {
            $this->applyWebhookResult($payment, $response, $eventId);
        } else {
            Log::warning('Webhook: payment/order not found', [
                'gateway' => $gateway,
                'event_id' => $eventId,
                'order_reference' => $orderReference,
            ]);
        }

        // 9. Record transaction
        if ($payment !== null) {
            $this->recordTransaction($payment, PaymentTransaction::EVENT_WEBHOOK, [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'response_status' => $response->status,
            ]);
        }

        // 10. Mark as processed
        $existingLog->update(['processed' => true]);

        return $response;
    }

    /**
     * Apply webhook result to payment and order states transactionally.
     */
    private function applyWebhookResult(Payment $payment, PaymentResponse $response, string $eventId): void
    {
        $this->applyGatewayResult($payment, $response);
    }

    private function applyDatafastResult(Payment $payment, PaymentResponse $response): void
    {
        DB::transaction(function () use ($payment, $response): void {
            [, $lockedPayment] = $this->lockOrderAndPayment($payment);

            if ($lockedPayment->isTerminal()) {
                return;
            }

            if (isset($response->payload['result_code']) && is_string($response->payload['result_code'])) {
                $lockedPayment->update(['gateway_response_code' => $response->payload['result_code']]);
            }
        });

        $this->applyGatewayResult($payment, $response);
    }

    /**
     * Apply provider result to payment and order states transactionally.
     *
     * Only orders in pending_payment can be changed by a gateway result. Repeated
     * notifications are ignored and incompatible ones are recorded as anomalies.
     */
    private function applyGatewayResult(Payment $payment, PaymentResponse $response): void
    {
        if (! in_array($response->status, ['completed', 'failed', 'expired'], true)) {
            return;
        }

        DB::transaction(function () use ($payment, $response): void {
            [$order, $lockedPayment] = $this->lockOrderAndPayment($payment);

            $isSettled = in_array($lockedPayment->status, [Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED], true);

            if (! $order->isPendingPayment() || $isSettled) {
                $isRepeatedResult = $order->status === Order::STATUS_CANCELED
                    ? $response->status !== 'completed'
                    : $lockedPayment->isCompleted() && $response->status === 'completed';

                if (! $isRepeatedResult) {
                    $this->recordGatewayAnomaly($order, $lockedPayment, $response);
                }

                return;
            }

            $fromStatus = $order->status;

            if ($response->status === 'completed') {
                $this->transitionPayment($lockedPayment, Payment::STATUS_COMPLETED, $response->transactionId);
                $order->update(['status' => Order::STATUS_PAID]);
                $this->statusHistoryRecorder->record($order, $fromStatus, Order::STATUS_PAID, null);
                event(new PaymentCompleted($order, $lockedPayment));

                return;
            }

            $this->transitionPayment($lockedPayment, Payment::STATUS_FAILED);
            $order->update(['status' => Order::STATUS_CANCELED]);
            $this->statusHistoryRecorder->record($order, $fromStatus, Order::STATUS_CANCELED, null);
            event(new PaymentFailed($order, $lockedPayment));
        });

        $payment->refresh();
    }

    /**
     * Lock the order and verify its current status still accepts payments.
     * Must be called inside a transaction, before touching any payment row.
     *
     * @throws PaymentOperationException
     */
    private function lockPayableOrder(Order $order): Order
    {
        $lockedOrder = Order::query()
            ->whereKey($order->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        if (! $lockedOrder->isPayable()) {
            throw PaymentOperationException::orderNotPayable();
        }

        return $lockedOrder;
    }

    /**
     * Lock always in the same order (order first, then payment) to avoid deadlocks
     * with cancellations and to decide on current data instead of a stale snapshot.
     *
     * @return array{Order, Payment}
     */
    private function lockOrderAndPayment(Payment $payment): array
    {
        $order = Order::query()
            ->whereKey($payment->order_id)
            ->lockForUpdate()
            ->firstOrFail();

        $lockedPayment = Payment::query()
            ->whereKey($payment->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        return [$order, $lockedPayment];
    }

    /**
     * Record once, for administrative review, a gateway result that cannot be applied.
     */
    private function recordGatewayAnomaly(Order $order, Payment $payment, PaymentResponse $response): void
    {
        $anomaly = [
            'gateway' => $payment->gateway,
            'order_reference' => $order->reference,
            'reason' => $order->status === Order::STATUS_CANCELED
                ? 'late_completed_notification_on_canceled_order'
                : 'gateway_result_incompatible_with_order_status',
            'order_status' => $order->status,
            'response_status' => $response->status,
            'transaction_id' => $response->transactionId,
        ];

        // Loose comparison: MySQL and SQLite may return JSON keys in a different order.
        $alreadyRecorded = $payment->transactions()
            ->where('event_type', PaymentTransaction::EVENT_ERROR)
            ->get()
            ->contains(fn (PaymentTransaction $transaction): bool => $transaction->payload == $anomaly);

        if ($alreadyRecorded) {
            return;
        }

        $this->recordTransaction($payment, PaymentTransaction::EVENT_ERROR, $anomaly);

        Log::warning('Gateway result not applied: incompatible with the current order status', [
            'order_reference' => $order->reference,
            'order_status' => $order->status,
            'payment_id' => $payment->id,
            'gateway' => $payment->gateway,
            'response_status' => $response->status,
        ]);
    }

    /**
     * Update payment status safely (only from allowed prior states).
     */
    private function transitionPayment(Payment $payment, string $newStatus, ?string $transactionId = null): bool
    {
        $terminalStatuses = [Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED];

        if (in_array($payment->status, $terminalStatuses, true)) {
            // Already terminal — idempotent, do not change
            return false;
        }

        $updateData = ['status' => $newStatus];
        if ($transactionId !== null) {
            $updateData['transaction_id'] = $transactionId;
        }

        $payment->update($updateData);

        return true;
    }

    /**
     * Approve a manual payment receipt (admin action).
     *
     * @throws PaymentOperationException
     */
    public function approveManualPayment(Order $order, Payment $payment, ?User $actor = null): void
    {
        DB::transaction(function () use ($order, $payment, $actor): void {
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedOrder->isValidating()) {
                throw PaymentOperationException::invalidStateTransition($lockedOrder->status, Order::STATUS_APPROVED);
            }

            $fromStatus = $lockedOrder->status;

            $payment->update(['status' => Payment::STATUS_COMPLETED]);
            $lockedOrder->update(['status' => Order::STATUS_APPROVED]);
            $this->statusHistoryRecorder->record(
                $lockedOrder,
                $fromStatus,
                Order::STATUS_APPROVED,
                $actor,
            );
            event(new OrderApproved($lockedOrder, $payment));
        });

        $order->refresh();

        Log::info('Manual payment approved', [
            'order_reference' => $order->reference,
            'payment_id' => $payment->id,
        ]);
    }

    /**
     * Reject a manual payment receipt (admin action).
     *
     * @throws PaymentOperationException
     */
    public function rejectManualPayment(Order $order, Payment $payment, string $reason, ?User $actor = null): void
    {
        DB::transaction(function () use ($order, $payment, $reason, $actor): void {
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $lockedOrder->isValidating()) {
                throw PaymentOperationException::invalidStateTransition($lockedOrder->status, Order::STATUS_PENDING_PAYMENT);
            }

            $fromStatus = $lockedOrder->status;

            $payment->update(['status' => Payment::STATUS_FAILED]);
            $lockedOrder->update(['status' => Order::STATUS_PENDING_PAYMENT]);

            // Record the rejection reason on the receipt
            $receipt = $lockedOrder->receipt;
            if ($receipt !== null) {
                $receipt->update(['rejection_reason' => $reason]);
            }

            $this->statusHistoryRecorder->record(
                $lockedOrder,
                $fromStatus,
                Order::STATUS_PENDING_PAYMENT,
                $actor,
                $reason,
            );
        });

        $order->refresh();

        Log::info('Manual payment rejected', [
            'order_reference' => $order->reference,
            'payment_id' => $payment->id,
        ]);
    }

    private function datafastGateway(): DatafastGateway
    {
        $adapter = $this->factory->make(Payment::GATEWAY_DATAFAST);

        if (! $adapter instanceof DatafastGateway) {
            throw PaymentOperationException::unsupportedGateway(Payment::GATEWAY_DATAFAST);
        }

        return $adapter;
    }

    private function findDatafastPayment(Order $order, string $paymentReference): Payment
    {
        $payment = Payment::query()
            ->where('order_id', $order->id)
            ->where('gateway', Payment::GATEWAY_DATAFAST)
            ->where('payment_method', Payment::METHOD_CARD)
            ->where('transaction_id', $paymentReference)
            ->first();

        if ($payment === null) {
            throw DatafastOperationException::verificationFailed();
        }

        return $payment;
    }

    private function datafastStoredCheckoutId(Payment $payment): ?string
    {
        $transactions = $payment->transactions()
            ->latest('id')
            ->get();

        $validator = new DatafastResourcePathValidator;

        foreach ($transactions as $transaction) {
            $payload = $transaction->payload;

            if (! is_array($payload)) {
                continue;
            }

            $checkoutId = $payload['checkout_id'] ?? $payload['payload_summary']['checkout_id'] ?? null;

            if (is_string($checkoutId) && $validator->isValidCheckoutId($checkoutId)) {
                return $checkoutId;
            }
        }

        return null;
    }

    private function newDatafastPaymentReference(): string
    {
        return 'DF'.Str::upper((string) Str::ulid());
    }

    /**
     * Record a payment lifecycle event in payment_transactions.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordTransaction(Payment $payment, string $eventType, array $payload): void
    {
        $payment->transactions()->create([
            'event_type' => $eventType,
            'payload' => $this->sanitizedPayload($payload),
        ]);
    }

    /**
     * Ensure the independent DEUNA API integration is explicitly enabled and configured.
     *
     * @throws PaymentOperationException
     */
    private function assertDeunaApiReady(): void
    {
        $config = config('payment.deuna', []);

        if (! (bool) ($config['enabled'] ?? false)) {
            throw PaymentOperationException::providerError('La integración API de Deuna no está habilitada.');
        }

        foreach (['base_url', 'merchant_id', 'api_key', 'webhook_secret'] as $key) {
            if (! is_string($config[$key] ?? null) || trim((string) $config[$key]) === '') {
                throw PaymentOperationException::providerError('La integración API de Deuna no está configurada.');
            }
        }
    }

    /**
     * Remove sensitive keys recursively from any logged payload (case-insensitive).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizedPayload(array $payload): array
    {
        $sensitiveKeys = [
            'api_key',
            'apikey',
            'secret',
            'password',
            'token',
            'authorization',
            'webhook_secret',
            'webhooksecret',
            'signature',
            'x-deuna-signature',
            'entity_id',
            'entityid',
            'mid',
            'tid',
            'eci',
            'pserv',
            'customer_identification',
            'identificationdocid',
            'pan',
            'card_number',
            'cardnumber',
            'cvv',
            'cvc',
            'expiry',
            'expiry_month',
            'expiry_year',
            'expiration',
            'expiration_date',
            'cardholder',
            'card_holder',
        ];

        $sanitized = [];

        foreach ($payload as $key => $value) {
            $normalizedKey = is_string($key) ? strtolower($key) : '';

            if ($normalizedKey !== '' && in_array($normalizedKey, $sensitiveKeys, true)) {
                $sanitized[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $sanitized[$key] = $this->sanitizedPayload($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }
}
