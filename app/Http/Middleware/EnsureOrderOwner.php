<?php

namespace App\Http\Middleware;

use App\Models\Order;
use App\Services\OrderAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 both for unknown orders and for orders of someone else, so that a
 * reference never reveals whether the order exists.
 */
class EnsureOrderOwner
{
    public function __construct(private readonly OrderAccessService $orderAccess) {}

    public function handle(Request $request, Closure $next): Response
    {
        $order = Order::query()
            ->where('reference', (string) $request->route('orderReference'))
            ->first();

        abort_unless($order !== null && $this->orderAccess->allows($order, $request->user()), 404);

        return $next($request);
    }
}
