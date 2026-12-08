<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Http\Requests\CheckoutRequest;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\CouponService;
use App\Services\DeliveryFeeService;
use App\Services\OrderPricingService;
use App\Services\WhishPayService;
use App\Support\SiteOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class CheckoutController extends Controller
{
    public function __construct(
        protected CartService $cartService,
        protected CheckoutService $checkoutService,
        protected OrderPricingService $pricingService,
        protected DeliveryFeeService $deliveryFeeService,
        protected WhishPayService $whishPayService,
        protected CouponService $couponService
    ) {}

    public function create(Request $request): View|RedirectResponse|Response
    {
        if ($redirect = $this->confirmEmailFirst()) {
            return $redirect;
        }

        $cart = $this->cartService->checkoutCart();
        $cart->load(['items.product.images', 'items.variant.images', 'items.offer.products']);

        if ($cart->items->isEmpty()) {
            $completedOrderId = $request->session()->pull('last_completed_order_id');

            if ($completedOrderId) {
                return redirect()
                    ->route('account.orders.show', $completedOrderId)
                    ->with('info', __('storefront.flash_order_already_placed'));
            }

            return redirect()->route('cart.index')->with('error', __('storefront.flash_bag_empty'));
        }

        $token = $request->session()->get('checkout_idempotency') ?? $this->checkoutService->newIdempotencyToken();
        $request->session()->put('checkout_idempotency', $token);

        $draft = $request->session()->get('checkout_draft', []);
        $regionId = old('delivery_region_id', data_get($draft, 'delivery_region_id'));
        $couponCode = $request->session()->get('checkout_coupon');

        try {
            $quote = $this->pricingService->quote(
                $cart,
                $couponCode,
                $regionId ? (int) $regionId : null,
                Auth::user()
            );
        } catch (ValidationException $e) {
            $errors = $e->errors();

            if ($couponCode && isset($errors['coupon'])) {
                $request->session()->forget('checkout_coupon');
                $couponCode = null;
            }

            if (isset($errors['delivery_region_id'])) {
                $regionId = null;
            }

            $quote = $this->pricingService->quote(
                $cart,
                $couponCode,
                $regionId ? (int) $regionId : null,
                Auth::user()
            );

            $request->session()->flash(
                'error',
                collect($errors)->flatten()->first() ?: __('storefront.flash_checkout_details_error')
            );
        }

        $addresses = Auth::user()?->addresses()
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get() ?? collect();

        return response()
            ->view('storefront.checkout', [
                'cart' => $cart,
                'quote' => $quote,
                'regions' => $this->deliveryFeeService->activeRegions(),
                'paymentMethods' => SiteOptions::enabledPaymentMethods(),
                'idempotencyToken' => $token,
                'addresses' => $addresses,
                'whishPayEnabled' => $this->whishPayService->isConfigured(),
                'draft' => $draft,
                'hasServerDraft' => $request->session()->hasOldInput() || filled($draft),
                'isBuyNow' => (bool) $cart->is_buy_now,
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    protected function confirmEmailFirst(): ?RedirectResponse
    {
        $user = Auth::user();
        if ($user && ! $user->emailIsConfirmed()) {
            return redirect()
                ->route('cart.index')
                ->with('error', __('storefront.email_confirm_before_checkout'));
        }

        return null;
    }

    public function applyCoupon(Request $request): RedirectResponse
    {
        $data = $request->validate(['coupon_code' => ['required', 'string', 'max:50']]);
        $code = trim($data['coupon_code']);
        $this->storeCheckoutDraft($request);

        $cart = $this->cartService->checkoutCart();
        $cart->load(['items.product.categories', 'items.variant']);

        try {
            $coupon = $this->couponService->findValid($code);
            $subtotal = (float) $this->cartService->subtotal($cart);
            $this->couponService->validateForCart($coupon, $cart, $subtotal, Auth::user());
        } catch (ValidationException $e) {
            $request->session()->forget('checkout_coupon');

            return back()
                ->withErrors($e->errors())
                ->withInput($request->except(['_token']));
        }

        $request->session()->put('checkout_coupon', $code);

        return back()
            ->with('success', __('storefront.flash_coupon_applied'))
            ->withInput($request->except(['_token', 'coupon_code']));
    }

    public function store(CheckoutRequest $request): RedirectResponse
    {
        if ($redirect = $this->confirmEmailFirst()) {
            return $redirect;
        }

        $this->storeCheckoutDraft($request);

        $token = $request->input('idempotency_token') ?: $request->session()->get('checkout_idempotency');

        $user = Auth::user();

        try {
            $order = $this->checkoutService->placeOrder($user, [
                ...$request->validated(),
                'coupon_code' => $request->session()->get('checkout_coupon'),
                'idempotency_token' => $token,
                'shipping' => $request->input('shipping'),
                'billing' => $request->input('billing'),
            ]);
        } catch (ValidationException $e) {
            if ($request->session()->has('checkout_coupon') && isset($e->errors()['coupon'])) {
                $request->session()->forget('checkout_coupon');
            }

            throw $e;
        }

        $request->session()->forget(['checkout_idempotency', 'checkout_coupon', 'checkout_draft']);
        $request->session()->put('last_completed_order_id', $order->id);

        if ($order->payment_method === PaymentMethod::WishAccount && $this->whishPayService->isConfigured()) {
            try {
                $collectUrl = $this->whishPayService->createPayment($order);

                return redirect()->away($collectUrl);
            } catch (RuntimeException $e) {
                return redirect()
                    ->route('account.orders.show', $order)
                    ->with('error', __('storefront.flash_order_placed_wish_error', ['message' => $e->getMessage()]))
                    ->with('order_just_placed', true);
            }
        }

        return redirect()
            ->route('account.orders.show', $order)
            ->with('success', __('storefront.flash_order_placed'))
            ->with('order_just_placed', true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function storeCheckoutDraft(Request $request): array
    {
        $existing = $request->session()->get('checkout_draft', []);

        $draft = [
            'shipping' => [
                'full_name' => $request->input('shipping.full_name', data_get($existing, 'shipping.full_name')),
                'phone' => $request->input('shipping.phone', data_get($existing, 'shipping.phone')),
                'line1' => $request->input('shipping.line1', data_get($existing, 'shipping.line1')),
                'line2' => $request->input('shipping.line2', data_get($existing, 'shipping.line2')),
                'city' => $request->input('shipping.city', data_get($existing, 'shipping.city')),
                'governorate' => $request->input('shipping.governorate', data_get($existing, 'shipping.governorate')),
            ],
            'payment_method' => $request->input('payment_method', data_get($existing, 'payment_method')),
            'delivery_region_id' => $request->input('delivery_region_id', data_get($existing, 'delivery_region_id')),
            'customer_note' => $request->input('customer_note', data_get($existing, 'customer_note')),
        ];

        $request->session()->put('checkout_draft', $draft);

        return $draft;
    }
}
