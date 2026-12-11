<?php

use App\Http\Controllers\Storefront\CodOrderController;
use App\Http\Controllers\Storefront\ProductController;
use App\Http\Controllers\Storefront\ProductFileController;
use Feeder\Core\Services\Storefront\StorefrontProductLinkService;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->view('unavailable', [
        'message' => 'Use a product link from your reseller to view a product.',
    ], 404);
})->name('storefront.home');

Route::get('/{token}/files/{uuid}/view', [ProductFileController::class, 'view'])
    ->where([
        'token' => '[A-Za-z0-9]{'.StorefrontProductLinkService::TOKEN_LENGTH.'}',
        'uuid' => '[A-Za-z0-9]+',
    ])
    ->name('storefront.product.file');

Route::post('/{token}/orders', [CodOrderController::class, 'store'])
    ->where('token', '[A-Za-z0-9]{'.StorefrontProductLinkService::TOKEN_LENGTH.'}')
    ->middleware('throttle:10,1')
    ->name('storefront.orders.store');

Route::get('/{token}', [ProductController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{'.StorefrontProductLinkService::TOKEN_LENGTH.'}')
    ->name('storefront.product.show');
