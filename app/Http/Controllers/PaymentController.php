<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentOperationException;
use App\Http\Requests\UploadReceiptRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderAccessService;
use App\Services\OrderStatusHistoryRecorder;
use App\Services\Payments\PaymentService;
use App\Services\ReceiptUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly ReceiptUploadService $receiptUploadService,
        private readonly OrderStatusHistoryRecorder $statusHistoryRecorder,
        private readonly OrderAccessService $orderAccess,
    ) {}

    /**
     * Show payment method selection and instructions for an order.
     */
    public function show(string $orderReference): View|RedirectResponse
    {
        $order = Order::query()
            ->with(['payments', 'receipt'])
            ->where('reference', $orderReference)
            ->firstOrFail();

        // Only orders pending payment can start a payment
        if (! $order->isPayable()) {
            return redirect()->route('orders.confirmation', ['orderReference' => $orderReference])
                ->with('info', match ($order->status) {
                    Order::STATUS_VALIDATING => 'Tu comprobante está siendo revisado.',
                    Order::STATUS_CANCELED => 'Este pedido fue cancelado y no admite pagos.',
                    default => 'Este pedido ya fue pagado.',
                });
        }

        $bankConfig = config('payment.bank', []);
        $enabledMethods = $this->normalizedEnabledMethods();
        $availableMethods = $this->availablePaymentMethods($enabledMethods);
        $deunaAvailable = in_array(Payment::METHOD_DEUNA, $availableMethods, true);
        $deunaQrUrl = $deunaAvailable ? trim((string) config('payment.deuna.qr_image_url', '')) : null;
        $datafastReadiness = $this->paymentService->datafastReadiness($order);

        return view('public.orders.payment', [
            'order' => $order,
            'bankConfig' => $bankConfig,
            'enabledMethods' => $enabledMethods,
            'availableMethods' => $availableMethods,
            'deunaAvailable' => $deunaAvailable,
            'deunaQrUrl' => $deunaQrUrl,
            'datafastReadiness' => $datafastReadiness,
        ]);
    }

    /**
     * Initialize a manual payment (bank transfer or DEUNA QR) for an order.
     */
    public function process(Request $request, string $orderReference): RedirectResponse
    {
        $validated = $request->validate([
            'payment_method' => ['required', 'string', 'in:transfer,deuna'],
        ]);

        $order = Order::query()
            ->where('reference', $orderReference)
            ->firstOrFail();

        if (! $order->isPayable()) {
            return back()->with('error', 'Este pedido no puede procesarse en este momento.');
        }

        $method = $validated['payment_method'];
        $availableMethods = $this->availablePaymentMethods($this->normalizedEnabledMethods());

        if (! in_array($method, $availableMethods, true)) {
            return back()->with('error', 'El método de pago seleccionado no está disponible.');
        }

        try {
            $this->paymentService->initialize($order, Payment::GATEWAY_MANUAL, $method);
        } catch (PaymentOperationException $e) {
            Log::info('Payment initialization rejected', [
                'order_reference' => $orderReference,
                'reason' => $e->getMessage(),
            ]);

            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('orders.payment.show', ['orderReference' => $orderReference]);
    }

    /**
     * Upload a receipt for a bank transfer or DEUNA QR manual payment.
     */
    public function uploadReceipt(UploadReceiptRequest $request, string $orderReference): RedirectResponse
    {
        $order = Order::query()
            ->with(['payments'])
            ->where('reference', $orderReference)
            ->firstOrFail();

        if (! $order->isPayable()) {
            return back()->with('error', 'No se puede adjuntar un comprobante a este pedido en su estado actual.');
        }

        $file = $request->file('receipt');
        $paymentMethod = $request->validated('payment_method');

        if (! in_array($paymentMethod, $this->availablePaymentMethods($this->normalizedEnabledMethods()), true)) {
            return back()->with('error', 'El método de pago seleccionado no está disponible.');
        }

        $reference = $request->validated('transaction_reference');
        $payment = $order->payments()
            ->where('gateway', Payment::GATEWAY_MANUAL)
            ->where('payment_method', $paymentMethod)
            ->where('status', Payment::STATUS_PENDING)
            ->latest('id')
            ->first();

        if ($payment === null) {
            try {
                $this->paymentService->initialize($order, Payment::GATEWAY_MANUAL, $paymentMethod);
                $order->refresh();
                $payment = $order->payments()
                    ->where('gateway', Payment::GATEWAY_MANUAL)
                    ->where('payment_method', $paymentMethod)
                    ->where('status', Payment::STATUS_PENDING)
                    ->latest('id')
                    ->first();
            } catch (PaymentOperationException $e) {
                return back()->with('error', $e->getMessage());
            }
        }

        try {
            $this->receiptUploadService->validateFile($file);

            DB::transaction(function () use ($file, $order, $paymentMethod, $reference, $payment, $request): void {
                $lockedOrder = Order::query()
                    ->whereKey($order->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedOrder->isPayable()) {
                    throw PaymentOperationException::orderNotPayable();
                }

                $fromStatus = $lockedOrder->status;

                $this->receiptUploadService->store($file, $lockedOrder, $paymentMethod, $reference, $payment);
                $lockedOrder->update(['status' => Order::STATUS_VALIDATING]);
                $this->statusHistoryRecorder->record(
                    $lockedOrder,
                    $fromStatus,
                    Order::STATUS_VALIDATING,
                    $request->user(),
                );
            });

            Log::info('Receipt submitted, order moved to validating', [
                'order_reference' => $orderReference,
            ]);
        } catch (PaymentOperationException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('orders.confirmation', ['orderReference' => $orderReference])
            ->with('success', 'Comprobante recibido. Tu pedido está siendo revisado por el equipo.');
    }

    /**
     * Handle a payment gateway return/callback.
     * MUST NOT update payment status — only reads current DB state.
     */
    public function callback(Request $request, string $gateway): View
    {
        $orderReference = $request->query('order_reference', '');

        $order = null;
        if ($orderReference !== '') {
            $order = Order::query()->where('reference', $orderReference)->first();
        }

        if ($order !== null && ! $this->orderAccess->allows($order, $request->user())) {
            $order = null;
        }

        return view('public.orders.payment-callback', [
            'order' => $order,
            'gateway' => $gateway,
        ]);
    }

    /**
     * @return array<int, string>
     */
    private function normalizedEnabledMethods(): array
    {
        $methods = config('payment.enabled_methods', ['transfer']);

        if (! is_array($methods)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $method): string => is_string($method) ? trim($method) : '', $methods),
            static fn (string $method): bool => $method !== '',
        ));
    }

    /**
     * @param  array<int, string>  $enabledMethods
     * @return array<int, string>
     */
    private function availablePaymentMethods(array $enabledMethods): array
    {
        $available = [];

        if (in_array(Payment::METHOD_TRANSFER, $enabledMethods, true)) {
            $available[] = Payment::METHOD_TRANSFER;
        }

        if (in_array(Payment::METHOD_DEUNA, $enabledMethods, true) && $this->deunaQrAvailable()) {
            $available[] = Payment::METHOD_DEUNA;
        }

        return $available;
    }

    /**
     * DEUNA QR manual depends only on a valid official QR image URL,
     * never on DEUNA API credentials or DEUNA_ENABLED.
     */
    private function deunaQrAvailable(): bool
    {
        return $this->isValidQrImageUrl(config('payment.deuna.qr_image_url'));
    }

    private function isValidQrImageUrl(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $url = trim($value);
        if ($url === '') {
            return false;
        }

        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return preg_match('/[\s\\\\]/', $url) !== 1;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['https', 'http'], true);
    }
}
