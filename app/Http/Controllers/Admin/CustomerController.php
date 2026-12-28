<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\View\View;

class CustomerController extends Controller
{
    private const PER_PAGE = 15;

    public function index(): View
    {
        $customers = Order::query()
            ->select(['id', 'customer_name', 'customer_email', 'customer_phone'])
            ->latestPerCustomer()
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return view('admin.customers.index', [
            'customers' => $customers,
        ]);
    }
}
