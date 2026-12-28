<?php

namespace App\Http\Controllers;

use App\Exceptions\CartOperationException;
use App\Exceptions\CheckoutOperationException;
use App\Exceptions\PromotionOperationException;
use App\Http\Requests\ApplyCouponRequest;
use App\Http\Requests\CheckoutFormRequest;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\OrderAccessService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\View\View;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly CheckoutService $checkoutService,
        private readonly OrderAccessService $orderAccess,
    ) {}

    public function create(Request $request): View|RedirectResponse
    {
        if ($this->cartService->isEmpty()) {
            return redirect()
                ->route('cart.index')
                ->with('warning', 'Agrega productos al carrito antes de continuar.');
        }

        $errors = $this->cartService->checkoutValidationErrors();

        if ($errors !== []) {
            return redirect()
                ->route('cart.index')
                ->with('error', $errors[0]);
        }

        $cart = $this->cartService->summary();

        try {
            $coupon = $this->checkoutService->couponSummary($cart['subtotal']);
        } catch (PromotionOperationException $exception) {
            return $this->couponRejected($exception, $request->old());
        }

        return view('public.checkout.create', [
            'cart' => $cart,
            'coupon' => $coupon,
        ]);
    }

    public function applyCoupon(ApplyCouponRequest $request): RedirectResponse
    {
        try {
            $this->checkoutService->applyCoupon($request->validated('coupon_code'));
        } catch (PromotionOperationException $exception) {
            return $this->couponRejected($exception, $request->input());
        }

        return $this->backToForm($request->except('coupon_code'))
            ->with('success', 'Cupón aplicado.');
    }

    public function removeCoupon(Request $request): RedirectResponse
    {
        $this->checkoutService->removeCoupon();

        return $this->backToForm($request->input())
            ->with('success', 'Cupón quitado.');
    }

    public function review(CheckoutFormRequest $request): View|RedirectResponse
    {
        if ($this->cartService->isEmpty()) {
            return redirect()
                ->route('cart.index')
                ->with('warning', 'Agrega productos al carrito antes de continuar.');
        }

        try {
            $this->cartService->assertReadyForCheckout();

            if ($request->filled('coupon_code')) {
                $this->checkoutService->applyCoupon($request->validated('coupon_code'));
            }

            $this->checkoutService->storeCheckoutData($request->safe()->except('coupon_code'));
            $summary = $this->checkoutService->buildReviewSummary();
        } catch (PromotionOperationException $exception) {
            return $this->couponRejected($exception, $request->input());
        } catch (CartOperationException|CheckoutOperationException $exception) {
            return redirect()
                ->route('cart.index')
                ->with('error', $exception->getMessage());
        }

        return view('public.checkout.review', [
            'review' => $summary,
        ]);
    }

    public function store(): RedirectResponse
    {
        try {
            $order = $this->checkoutService->placeOrder(auth()->user());
        } catch (PromotionOperationException $exception) {
            return $this->couponRejected($exception, $this->checkoutService->checkoutData());
        } catch (CheckoutOperationException $exception) {
            return redirect()
                ->route('cart.index')
                ->with('error', $exception->getMessage());
        }

        $this->orderAccess->grantToSession($order);

        return redirect()
            ->route('orders.confirmation', $order->reference)
            ->with('success', 'Tu pedido fue registrado correctamente.');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function couponRejected(PromotionOperationException $exception, array $input): RedirectResponse
    {
        $message = $exception->getMessage();

        if ($this->checkoutService->couponCode() !== null) {
            $this->checkoutService->removeCoupon();
            $message .= ' Lo quitamos de tu compra.';
        }

        return $this->backToForm($input)->withErrors(['coupon_code' => $message]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function backToForm(array $input): RedirectResponse
    {
        return redirect()
            ->route('checkout.create')
            ->withInput(array_filter(Arr::except($input, ['_token', '_method']), 'is_string'));
    }
}
