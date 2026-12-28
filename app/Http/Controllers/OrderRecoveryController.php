<?php

namespace App\Http\Controllers;

use App\Http\Requests\RequestOrderRecoveryRequest;
use App\Http\Requests\VerifyOrderRecoveryRequest;
use App\Services\OrderRecoveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class OrderRecoveryController extends Controller
{
    public function __construct(private readonly OrderRecoveryService $recovery) {}

    public function create(): View
    {
        return view('public.orders.recovery.create', [
            'isAvailable' => $this->recovery->isAvailable(),
        ]);
    }

    public function store(RequestOrderRecoveryRequest $request): RedirectResponse
    {
        if (! $this->recovery->isAvailable()) {
            return to_route('orders.recovery.create')
                ->with('error', 'La recuperación de pedidos no está disponible en este momento.');
        }

        $secondsToWait = $this->recovery->request((string) $request->validated('reference'), $request->ip());

        if ($secondsToWait !== null) {
            $minutes = (int) ceil($secondsToWait / 60);

            return to_route('orders.recovery.create')
                ->withInput()
                ->withErrors(['reference' => "Demasiadas solicitudes. Inténtalo nuevamente en {$minutes} min."]);
        }

        return to_route('orders.recovery.code');
    }

    public function code(): View|RedirectResponse
    {
        if (! $this->recovery->hasPendingChallenge()) {
            return to_route('orders.recovery.create');
        }

        return view('public.orders.recovery.code');
    }

    public function verify(VerifyOrderRecoveryRequest $request): RedirectResponse
    {
        if (! $this->recovery->hasPendingChallenge()) {
            return to_route('orders.recovery.create');
        }

        $order = $this->recovery->verify((string) $request->validated('recovery_code'));

        if ($order === null) {
            return to_route('orders.recovery.code')
                ->withErrors(['recovery_code' => 'El código no es válido o ya venció.']);
        }

        return to_route('orders.confirmation', $order->reference)
            ->with('success', 'Recuperaste el acceso a tu pedido en este navegador.');
    }
}
