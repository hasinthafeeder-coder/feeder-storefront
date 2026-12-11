<?php

namespace App\Services\Storefront;

use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\StorefrontProductLink;
use Feeder\Core\Services\ProductEligibilityService;
use Feeder\Core\Services\StockService;
use Feeder\Core\Services\Storefront\StorefrontCourierChargeResolver;
use Feeder\Core\Services\Storefront\StorefrontProductLinkService;
use Feeder\Core\Support\CurrencyDisplay;
use Illuminate\Validation\ValidationException;

class StorefrontProductPageService
{
    public function __construct(
        private readonly StorefrontProductLinkService $storefrontProductLinkService,
        private readonly ProductEligibilityService $productEligibilityService,
        private readonly StockService $stockService,
        private readonly StorefrontCourierChargeResolver $courierChargeResolver,
    ) {}

    public function resolveEligibleLink(string $token): ?StorefrontProductLink
    {
        return $this->storefrontProductLinkService->resolveEligibleByToken($token);
    }

    /**
     * Display order and native labels for the three storefront description languages.
     *
     * @var list<array{code: string, label: string}>
     */
    private const DESCRIPTION_LANGUAGES = [
        ['code' => 'si', 'label' => 'සිංහල'],
        ['code' => 'en', 'label' => 'English'],
        ['code' => 'ta', 'label' => 'தமிழ்'],
    ];

    /**
     * @return array{
     *     token: string,
     *     name: string,
     *     sku: string,
     *     price: float,
     *     compare_at_price: ?float,
     *     currency: string,
     *     short_description: string,
     *     description: string,
     *     descriptions: list<array{code: string, label: string, text: string}>,
     *     warranty: string,
     *     availability: string,
     *     highlights: list<string>,
     *     images: list<string>,
     *     price_locked: bool,
     *     orderable: bool,
     *     requires_variant_selection: bool,
     *     courier_charge: float,
     *     courier_first_kg_fee: float,
     *     courier_additional_kg_fee: float,
     *     company_name: string,
     *     variants: list<array{
     *         uuid: string,
     *         label: string,
     *         sku: string,
     *         price: float,
     *         weight: float,
     *         availability: string
     *     }>,
     *     default_variant_uuid: ?string
     * }
     */
    public function buildViewProduct(StorefrontProductLink $link): array
    {
        /** @var Product $product */
        $product = $link->product;
        $link->loadMissing(['reseller.company']);
        $product->loadMissing(['variants', 'images.file', 'descriptions', 'category', 'market.country', 'market.currency']);

        $sellableVariants = $this->sellableVariants($product);
        $defaultVariant = $sellableVariants[0] ?? null;
        $currency = CurrencyDisplay::currencyFromMarket($product->market);
        $currencyLabel = $currency?->symbol ?: ($currency?->iso_code ?: '');
        $priceLocked = (bool) $product->price_locked;
        $orderable = $this->isOrderable($link, $product, $defaultVariant);
        $descriptions = $this->availableDescriptions($product);
        $description = $this->primaryDescription($product);

        $variantPayload = [];
        foreach ($sellableVariants as $variant) {
            $price = $this->unitPriceForDisplay($link, $product, $variant);
            $stock = $this->remainingStock($variant);

            $variantPayload[] = [
                'uuid' => (string) $variant->uuid,
                'label' => (string) $variant->name,
                'sku' => $this->skuForVariant($variant),
                'price' => $price,
                'weight' => round((float) ($variant->weight ?? 0), 3),
                'availability' => $stock > 0 ? 'In stock' : 'Out of stock',
            ];
        }

        $defaultPrice = $defaultVariant !== null
            ? $this->unitPriceForDisplay($link, $product, $defaultVariant)
            : 0.0;
        $defaultStock = $this->remainingStock($defaultVariant);
        $defaultWeight = $defaultVariant !== null
            ? round((float) ($defaultVariant->weight ?? 0), 3)
            : 0.0;
        $pricingParams = $product->market_id !== null
            ? $this->courierChargeResolver->pricingParamsForSupplierMarket(
                (int) $product->supplier_id,
                (int) $product->market_id,
            )
            : null;
        $firstKgFee = (float) ($pricingParams['first_kg_fee'] ?? 0);
        $additionalKgFee = (float) ($pricingParams['additional_kg_fee'] ?? 0);
        $courierCharge = $product->market_id !== null
            ? $this->courierChargeResolver->resolveForSupplierMarket(
                (int) $product->supplier_id,
                (int) $product->market_id,
                $defaultWeight,
            )
            : 0.0;
        $companyName = trim((string) ($link->reseller?->company?->name ?? ''));

        return [
            'token' => (string) $link->token,
            'name' => (string) $product->name,
            'sku' => $this->skuForVariant($defaultVariant),
            'price' => $defaultPrice,
            'compare_at_price' => null,
            'currency' => $currencyLabel !== '' ? $currencyLabel : 'Rs.',
            'short_description' => $this->shortDescription($description),
            'description' => $description !== '' ? $description : (string) $product->name,
            'descriptions' => $descriptions,
            'warranty' => $product->hasWarranty()
                ? trim((string) $product->warranty_period)
                : 'No warranty listed',
            'availability' => $defaultStock > 0 ? 'In stock' : 'Out of stock',
            'highlights' => $this->highlights($product),
            'images' => $this->imageUrls($link, $product),
            'price_locked' => $priceLocked,
            'orderable' => $orderable,
            'requires_variant_selection' => count($sellableVariants) > 1,
            'courier_charge' => $courierCharge,
            'courier_first_kg_fee' => $firstKgFee,
            'courier_additional_kg_fee' => $additionalKgFee,
            'company_name' => $companyName,
            'variants' => $variantPayload,
            'default_variant_uuid' => $defaultVariant?->uuid !== null
                ? (string) $defaultVariant->uuid
                : null,
        ];
    }

    /**
     * @return list<ProductVariant>
     */
    public function sellableVariants(Product $product): array
    {
        $product->loadMissing('variants');

        return $product->variants
            ->sortBy(fn (ProductVariant $variant) => [(int) $variant->sort_order, (int) $variant->id])
            ->values()
            ->filter(fn (ProductVariant $variant) => $this->productEligibilityService->isVariantSellable($variant))
            ->values()
            ->all();
    }

    private function isOrderable(
        StorefrontProductLink $link,
        Product $product,
        ?ProductVariant $variant,
    ): bool {
        if ($variant === null) {
            return false;
        }

        if ((bool) $product->price_locked) {
            return true;
        }

        return $link->selected_selling_price !== null;
    }

    private function unitPriceForDisplay(
        StorefrontProductLink $link,
        Product $product,
        ProductVariant $variant,
    ): float {
        try {
            return $this->storefrontProductLinkService->resolveUnitSellingPriceForOrder(
                $link,
                $product,
                $variant,
            );
        } catch (ValidationException) {
            if ((bool) $product->price_locked && $variant->selling_price !== null) {
                return (float) $variant->selling_price;
            }

            if ($link->selected_selling_price !== null) {
                return (float) $link->selected_selling_price;
            }

            return 0.0;
        }
    }

    /**
     * @return list<array{code: string, label: string, text: string}>
     */
    private function availableDescriptions(Product $product): array
    {
        $product->loadMissing('descriptions');

        $available = [];

        foreach (self::DESCRIPTION_LANGUAGES as $language) {
            $text = trim((string) ($product->descriptionFor($language['code']) ?? ''));

            if ($text === '') {
                continue;
            }

            $available[] = [
                'code' => $language['code'],
                'label' => $language['label'],
                'text' => $text,
            ];
        }

        return $available;
    }

    private function primaryDescription(Product $product): string
    {
        $preferred = $product->descriptionFor('en');

        if (filled($preferred)) {
            return trim((string) $preferred);
        }

        foreach (self::DESCRIPTION_LANGUAGES as $language) {
            $text = trim((string) ($product->descriptionFor($language['code']) ?? ''));

            if ($text !== '') {
                return $text;
            }
        }

        $first = $product->descriptions->first()?->description;

        return filled($first) ? trim((string) $first) : '';
    }

    private function shortDescription(string $description): string
    {
        $normalized = trim(preg_replace('/\s+/', ' ', strip_tags($description)) ?? '');

        if ($normalized === '') {
            return '';
        }

        if (mb_strlen($normalized) <= 180) {
            return $normalized;
        }

        return rtrim(mb_substr($normalized, 0, 177)).'...';
    }

    /**
     * @return list<string>
     */
    private function highlights(Product $product): array
    {
        $highlights = [];

        if ($product->hasWarranty()) {
            $highlights[] = 'Warranty: '.trim((string) $product->warranty_period);
        }

        if ($product->category?->name) {
            $highlights[] = 'Category: '.$product->category->name;
        }

        if ($product->market?->country?->name) {
            $highlights[] = 'Market: '.$product->market->country->name;
        }

        return $highlights;
    }

    private function skuForVariant(?ProductVariant $variant): string
    {
        if ($variant === null) {
            return '—';
        }

        if (filled($variant->barcode)) {
            return (string) $variant->barcode;
        }

        return (string) ($variant->uuid ?: $variant->id);
    }

    private function remainingStock(?ProductVariant $variant): int
    {
        if ($variant === null) {
            return 0;
        }

        $stockByVariant = $this->stockService->remainingStockForVariants([(int) $variant->id]);

        return (int) ($stockByVariant[(int) $variant->id] ?? 0);
    }

    /**
     * @return list<string>
     */
    private function imageUrls(StorefrontProductLink $link, Product $product): array
    {
        $fallback = asset('assets/images/product-details1.jpg');

        $images = $product->images
            ->sortBy([
                ['is_primary', 'desc'],
                ['sort_order', 'asc'],
                ['id', 'asc'],
            ])
            ->values()
            ->map(function ($image) use ($link) {
                $uuid = $image->file_uuid ?: $image->file?->uuid;

                if (! filled($uuid)) {
                    return null;
                }

                return route('storefront.product.file', [
                    'token' => $link->token,
                    'uuid' => $uuid,
                ]);
            })
            ->filter()
            ->values()
            ->all();

        return $images !== [] ? $images : [$fallback];
    }
}
