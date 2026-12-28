<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\OrderOperationException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CancelOrderRequest;
use App\Http\Requests\Admin\IndexOrderRequest;
use App\Http\Requests\Admin\UpdateOrderStatusRequest;
use App\Models\Order;
use App\Services\OrderStatusService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class OrderController extends Controller
{
    private const PER_PAGE = 15;

    /**
     * @var array<string, string>
     */
    private const STATUS_LABELS = [
        Order::STATUS_PENDING_PAYMENT => 'Pendiente de pago',
        Order::STATUS_VALIDATING => 'Validando',
        Order::STATUS_PAID => 'Pagado',
        Order::STATUS_APPROVED => 'Aprobado',
        Order::STATUS_PREPARING => 'En preparación',
        Order::STATUS_SHIPPED => 'Despachado',
        Order::STATUS_DELIVERED => 'Entregado',
        Order::STATUS_CANCELED => 'Cancelado',
    ];

    /**
     * @var array<string, string>
     */
    private const DELIVERY_METHOD_LABELS = [
        Order::DELIVERY_STORE_PICKUP => 'Retiro en tienda',
        Order::DELIVERY_HOME => 'Entrega a domicilio',
    ];

    public function __construct(
        private readonly OrderStatusService $orderStatusService,
    ) {}

    public function index(IndexOrderRequest $request): View
    {
        $validated = $request->validated();

        $search = $validated['q'] ?? null;
        $status = $validated['status'] ?? null;
        $deliveryMethod = $validated['delivery_method'] ?? null;
        $dateFrom = $validated['date_from'] ?? null;
        $dateTo = $validated['date_to'] ?? null;

        $query = Order::query()
            ->select([
                'id',
                'reference',
                'customer_name',
                'customer_email',
                'customer_identification',
                'delivery_method',
                'total',
                'status',
                'created_at',
            ]);

        if (is_string($search) && $search !== '') {
            $pattern = '%'.$this->escapeLike($search).'%';

            $query->where(function (Builder $subQuery) use ($pattern): void {
                $subQuery->where('reference', 'like', $pattern)
                    ->orWhere('customer_name', 'like', $pattern)
                    ->orWhere('customer_email', 'like', $pattern)
                    ->orWhere('customer_identification', 'like', $pattern);
            });
        }

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        if (is_string($deliveryMethod) && $deliveryMethod !== '') {
            $query->where('delivery_method', $deliveryMethod);
        }

        if (is_string($dateFrom) && $dateFrom !== '') {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if (is_string($dateTo) && $dateTo !== '') {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $orders = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $filters = [
            'q' => $search ?? '',
            'status' => $status ?? '',
            'delivery_method' => $deliveryMethod ?? '',
            'date_from' => $dateFrom ?? '',
            'date_to' => $dateTo ?? '',
        ];

        $hasFilters = $search !== null
            || $status !== null
            || $deliveryMethod !== null
            || $dateFrom !== null
            || $dateTo !== null;

        return view('admin.orders.index', [
            'orders' => $orders,
            'filters' => $filters,
            'hasFilters' => $hasFilters,
            'statusOptions' => self::STATUS_LABELS,
            'deliveryMethodOptions' => self::DELIVERY_METHOD_LABELS,
        ]);
    }

    public function show(int $id): View
    {
        $order = Order::query()
            ->with([
                'items' => fn ($query) => $query->select([
                    'id',
                    'order_id',
                    'product_id',
                    'product_name',
                    'product_sku',
                    'quantity',
                    'unit_price',
                    'subtotal',
                ])->orderBy('id'),
                'payments' => fn ($query) => $query->select([
                    'id',
                    'order_id',
                    'gateway',
                    'payment_method',
                    'amount',
                    'currency',
                    'status',
                    'transaction_id',
                    'gateway_response_code',
                    'created_at',
                    'updated_at',
                ])->orderByDesc('id'),
                'receipt:id,order_id,payment_id,original_filename,payment_method,transaction_reference,rejection_reason,uploaded_at',
                'statusHistories' => fn ($query) => $query
                    ->with('changedBy:id,name')
                    ->orderBy('created_at')
                    ->orderBy('id'),
            ])
            ->findOrFail($id);

        return view('admin.orders.show', [
            'order' => $order,
            'statusOptions' => self::STATUS_LABELS,
            'deliveryMethodOptions' => self::DELIVERY_METHOD_LABELS,
            'allowedNextStatuses' => $this->orderStatusService->allowedNextStatuses($order),
            'canBeCanceled' => $this->orderStatusService->canBeCanceled($order),
        ]);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, int $id): RedirectResponse
    {
        $order = Order::query()->findOrFail($id);

        try {
            $this->orderStatusService->transition(
                $order,
                (string) $request->validated('status'),
                $request->user(),
                $request->validated('reason'),
            );
        } catch (OrderOperationException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.orders.show', $order->id)
            ->with('success', 'Estado del pedido actualizado correctamente.');
    }

    public function cancel(CancelOrderRequest $request, int $id): RedirectResponse
    {
        $order = Order::query()->findOrFail($id);

        try {
            $this->orderStatusService->cancelPendingOrder(
                $order,
                $request->user(),
                (string) $request->validated('reason'),
            );
        } catch (OrderOperationException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.orders.show', $order->id)
            ->with('success', 'Pedido cancelado y reservas de inventario liberadas correctamente.');
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
