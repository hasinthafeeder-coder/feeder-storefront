<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\Storefront\StorefrontProductPageService;
use Illuminate\Http\Response;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function __construct(
        private readonly StorefrontProductPageService $productPageService,
    ) {}

    public function show(string $token): View|Response
    {
        $link = $this->productPageService->resolveEligibleLink($token);

        if ($link === null) {
            return response()
                ->view('unavailable', [
                    'message' => 'This product is unavailable.',
                    'brandName' => 'Feeder',
                ], 404);
        }

        $product = $this->productPageService->buildViewProduct($link);
        $brandName = trim((string) ($product['company_name'] ?? ''));

        return view('product', [
            'product' => $product,
            'brandName' => $brandName !== '' ? $brandName : 'Feeder',
        ]);
    }
}
