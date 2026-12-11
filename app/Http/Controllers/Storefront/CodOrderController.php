<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\StoreCodOrderRequest;
use App\Services\Storefront\StorefrontCodOrderService;
use App\Services\Storefront\StorefrontProductPageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class CodOrderController extends Controller
{
    public function __construct(
        private readonly StorefrontCodOrderService $codOrderService,
        private readonly StorefrontProductPageService $productPageService,
    ) {}

    public function store(StoreCodOrderRequest $request, string $token): RedirectResponse|Response
    {
        $link = $this->productPageService->resolveEligibleLink($token);

        if ($link === null) {
            return response()
                ->view('unavailable', [
                    'message' => 'This product link is invalid or no longer available.',
                    'brandName' => 'Feeder',
                ], 404);
        }

        try {
            $result = $this->codOrderService->placeCodOrder($token, $request->orderInput());
        } catch (ValidationException $exception) {
            return redirect()
                ->route('storefront.product.show', ['token' => $token])
                ->withInput($request->except(['unit_selling_price', 'selected_selling_price', 'product_id', 'reseller_id', 'supplier_id', 'source', 'status']))
                ->withErrors($exception->errors());
        }

        $order = $result['order'];

        return redirect()
            ->route('storefront.product.show', ['token' => $token])
            ->with(
                'success',
                $result['replayed']
                    ? 'Your order was already received. Reference: '.($order->order_number ?: $order->uuid)
                    : 'Order placed successfully. Reference: '.($order->order_number ?: $order->uuid)
            );
    }
}
