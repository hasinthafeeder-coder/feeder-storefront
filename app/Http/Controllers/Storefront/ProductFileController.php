<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Services\FileServer\FileProxyService;
use App\Services\Storefront\StorefrontProductPageService;
use Illuminate\Http\Response;

class ProductFileController extends Controller
{
    public function __construct(
        private readonly StorefrontProductPageService $productPageService,
        private readonly FileProxyService $fileProxyService,
    ) {}

    public function view(string $token, string $uuid): Response
    {
        $link = $this->productPageService->resolveEligibleLink($token);

        if ($link === null) {
            abort(404);
        }

        $link->loadMissing('product.images.file');

        $belongsToProduct = $link->product?->images
            ->contains(function ($image) use ($uuid): bool {
                $imageUuid = $image->file_uuid ?: $image->file?->uuid;

                return filled($imageUuid) && (string) $imageUuid === (string) $uuid;
            }) ?? false;

        if (! $belongsToProduct) {
            abort(404);
        }

        return $this->fileProxyService->view($uuid);
    }
}
