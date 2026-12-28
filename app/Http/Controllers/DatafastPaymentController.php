<?php

namespace App\Http\Controllers;

use App\DTOs\PaymentResponse;
use App\Exceptions\PaymentOperationException;
use App\Http\Requests\DatafastResultRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderAccessService;
use App\Services\Payments\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class DatafastPaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly OrderAccessService $orderAccess,
    ) {}

    public function widget(string $orderReference, string $paymentReference): View|RedirectResponse
    {
        $order = Order::query()
            ->where('reference', $orderReference)
            ->firstOrFail();

        if (! $order->isPayable()) {
            return redirect()->route('orders.confirmation', ['orderReference' => $orderReference])
                ->with('info', 'Este pedido no admite nuevos pagos.');
        }

        try {
            $widget = $this->paymentService->datafastWidgetData($order, $paymentReference);
        } catch (PaymentOperationException $exception) {
            Log::info('Datafast widget unavailable', [
                'gateway' => 'datafast',
                'order_reference' => $orderReference,
                'payment_reference' => $paymentReference,
                'failure_category' => 'widget_unavailable',
            ]);

            return redirect()
                ->route('orders.payment.show', ['orderReference' => $orderReference])
                ->with('error', $exception->getMessage());
        }

        return view('public.orders.datafast-widget', [
            'order' => $order,
            'widget' => $widget,
        ]);
    }

    public function result(
        DatafastResultRequest $request,
        string $orderReference,
        string $paymentReference,
    ): View {
        $order = Order::query()
            ->where('reference', $orderReference)
            ->first();

        if ($order === null) {
            return $this->resultWithoutOrder();
        }

        try {
            $paymentResponse = $this->paymentService->handleDatafastResult(
                $order,
                $paymentReference,
                (string) $request->validated('resourcePath'),
            );
        } catch (PaymentOperationException $exception) {
            Log::warning('Datafast result could not be verified safely', [
                'gateway' => 'datafast',
                'order_reference' => $orderReference,
                'payment_reference' => $paymentReference,
                'failure_category' => 'result_verification',
            ]);

            $paymentResponse = PaymentResponse::pending(
                transactionId: $paymentReference,
                message: $exception->getMessage(),
                payload: ['gateway' => 'datafast'],
            );
        }

        if (! $this->orderAccess->allows($order, $request->user())) {
            return $this->resultWithoutOrder();
        }

        // The page reflects what was persisted, not what the gateway answered.
        $order->refresh();
        $hasUnappliedCapture = $paymentResponse->status === Payment::STATUS_COMPLETED
            && ! $order->payments()
                ->where('transaction_id', $paymentReference)
                ->where('status', Payment::STATUS_COMPLETED)
                ->exists();

        return view('public.orders.datafast-result', [
            'order' => $order,
            'hasUnappliedCapture' => $hasUnappliedCapture,
            'paymentResponse' => $paymentResponse,
        ]);
    }

    /**
     * Same answer for unknown orders and for visitors who do not own the order.
     */
    private function resultWithoutOrder(): View
    {
        return view('public.orders.payment-callback', ['order' => null, 'gateway' => 'datafast']);
    }
}
