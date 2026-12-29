<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    /**
     * The dashboard is open to every active staff member, but only admins see business metrics.
     */
    public function index(Request $request): View
    {
        return view('admin.dashboard', [
            'metrics' => $request->user()->role === UserRole::Admin ? $this->metrics() : null,
        ]);
    }

    /**
     * @return array{month: string, monthlySales: string|float|int, validatingOrders: int, stockAlerts: int}
     */
    private function metrics(): array
    {
        $monthStart = now()->toImmutable()->startOfMonth();

        return [
            'month' => $monthStart->locale('es')->translatedFormat('F \d\e Y'),
            'monthlySales' => Order::query()
                ->soldBetween($monthStart, $monthStart->addMonth())
                ->sum('total'),
            'validatingOrders' => Order::query()
                ->where('status', Order::STATUS_VALIDATING)
                ->count(),
            'stockAlerts' => Inventory::query()
                ->join('products', 'products.id', '=', 'inventories.product_id')
                ->whereNull('products.deleted_at')
                ->alerting()
                ->count(),
        ];
    }
}
