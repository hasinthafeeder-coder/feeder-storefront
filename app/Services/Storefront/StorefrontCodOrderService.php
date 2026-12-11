<?php

namespace App\Services\Storefront;

use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderType;
use Feeder\Core\Exceptions\ConflictingCustomerIdentityException;
use Feeder\Core\Exceptions\DuplicateOrderWarningException;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\StorefrontCodSubmission;
use Feeder\Core\Models\StorefrontProductLink;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\ProductEligibilityService;
use Feeder\Core\Services\Storefront\StorefrontCourierChargeResolver;
use Feeder\Core\Services\Storefront\StorefrontProductLinkService;
use Feeder\Core\Services\UuidService;
use App\Http\Requests\Storefront\StoreCodOrderRequest;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Thin storefront adapter for COD create through OrderService::create.
 *
 * Reseller/product/supplier/market/variant/price are derived only from a
 * validated referral link and ERP data. Browser IDs and prices are ignored.
 */
class StorefrontCodOrderService
{
    private const PROCESSING_STALE_SECONDS = 120;

    public function __construct(
        private readonly StorefrontProductLinkService $storefrontProductLinkService,
        private readonly OrderService $orderService,
        private readonly ProductEligibilityService $productEligibilityService,
        private readonly StorefrontCourierChargeResolver $courierChargeResolver,
    ) {}

    /**
     * @param  array{
     *     submission_key: string,
     *     first_name: string,
     *     last_name: string,
     *     phone: string,
     *     phone_secondary: string,
     *     delivery_address: string,
     *     quantity: int,
     *     variant_uuid?: ?string
     * }  $input
     * @return array{order: Order, replayed: bool}
     */
    public function placeCodOrder(string $token, array $input): array
    {
        $quantity = (int) $input['quantity'];
        if ($quantity < 1 || $quantity > StoreCodOrderRequest::MAX_QUANTITY) {
            throw ValidationException::withMessages([
                'quantity' => ['Quantity must be between 1 and '.StoreCodOrderRequest::MAX_QUANTITY.'.'],
            ]);
        }

        $submissionKey = $this->normalizeSubmissionKey((string) $input['submission_key']);
        $link = $this->requireEligibleLink($token);
        $fingerprint = $this->requestFingerprint($link, $input);

        return DB::transaction(function () use ($link, $input, $submissionKey, $fingerprint): array {
            $submission = $this->claimOrLoadSubmission($link, $submissionKey, $fingerprint);

            if ($submission->isCompleted()) {
                $order = Order::query()->with(['items', 'address', 'statusHistories'])->find($submission->order_id);

                if ($order === null) {
                    throw ValidationException::withMessages([
                        'submission_key' => ['The previous order submission could not be loaded. Contact support with your submission reference.'],
                    ]);
                }

                return ['order' => $order, 'replayed' => true];
            }

            try {
                $order = $this->createOrderFromLink($link, $input);

                $submission->forceFill([
                    'order_id' => $order->id,
                    'status' => StorefrontCodSubmission::STATUS_COMPLETED,
                    'processing_started_at' => null,
                ])->save();

                return [
                    'order' => $order->fresh(['items', 'address', 'statusHistories']) ?? $order,
                    'replayed' => false,
                ];
            } catch (Throwable $exception) {
                // Outer transaction rolls back the processing row on failure.
                throw $this->mapCreateException($exception);
            }
        });
    }

    /**
     * @param  array{
     *     first_name: string,
     *     last_name: string,
     *     phone: string,
     *     phone_secondary: string,
     *     delivery_address: string,
     *     quantity: int,
     *     variant_uuid?: ?string
     * }  $input
     */
    private function createOrderFromLink(StorefrontProductLink $link, array $input): Order
    {
        $product = $link->product;
        $resellerActor = $link->reseller;

        if ($product === null || $resellerActor === null) {
            throw ValidationException::withMessages([
                'token' => ['This product link is unavailable.'],
            ]);
        }

        if (! (bool) $product->price_locked && $link->selected_selling_price === null) {
            throw ValidationException::withMessages([
                'product' => ['This product is unavailable for online ordering because no selling price was saved on the link.'],
            ]);
        }

        $variant = $this->resolveSelectedVariant($product, $input['variant_uuid'] ?? null);
        $unitSellingPrice = $this->storefrontProductLinkService->resolveUnitSellingPriceForOrder(
            $link,
            $product,
            $variant,
        );
        $owner = $this->resolveResellerOwner($resellerActor);
        $company = $owner->company;

        if ($company === null) {
            throw ValidationException::withMessages([
                'token' => ['The reseller company for this product link is unavailable.'],
            ]);
        }

        $product->loadMissing('market.country');
        $market = $product->market;

        if ($market === null || $market->country_id === null) {
            throw ValidationException::withMessages([
                'product' => ['This product market is unavailable for ordering.'],
            ]);
        }

        $countryId = (int) $market->country_id;
        $customerName = $this->customerName($input['first_name'], $input['last_name']);
        $address = trim((string) $input['delivery_address']);
        $quantity = (int) $input['quantity'];
        $unitWeight = round((float) ($variant->weight ?? 0), 3);
        $totalWeight = round($unitWeight * $quantity, 3);
        $courierFeeAmount = $this->courierChargeResolver->resolveForSupplierMarket(
            (int) $product->supplier_id,
            (int) $market->id,
            $totalWeight,
        );

        $payload = [
            'source' => OrderSource::WEB,
            'order_type' => OrderType::NEW,
            'market_id' => (int) $market->id,
            'reseller_id' => (int) $owner->id,
            'reseller_company_id' => (int) $company->id,
            'supplier_id' => (int) $product->supplier_id,
            'created_by' => (int) $owner->id,
            'available_in_pool' => false,
            'cca_id' => null,
            'draft_courier_id' => null,
            'draft_courier_service_id' => null,
            'draft_courier_city_id' => null,
            'customer' => [
                'display_name' => $customerName,
                'primary_country_id' => $countryId,
                'primary_phone' => trim((string) $input['phone']),
                'primary_phone_country_id' => $countryId,
                'secondary_phone' => trim((string) $input['phone_secondary']),
                'secondary_phone_country_id' => $countryId,
            ],
            'address' => [
                'recipient_name' => $customerName,
                'line1' => $address,
                'line2' => null,
                'city_name' => null,
                'district_name' => null,
                'postal_code' => null,
                'country_id' => $countryId,
                'full_address_text' => $address,
            ],
            'items' => [[
                'product_variant_id' => (int) $variant->id,
                'quantity' => $quantity,
                'unit_selling_price' => $unitSellingPrice,
                'unit_weight' => $unitWeight,
            ]],
            'discount_amount' => 0,
            'courier_fee_amount' => $courierFeeAmount,
            'duplicate_warning_overridden' => false,
            'after_hours_warning_shown' => false,
        ];

        return $this->orderService->create($payload);
    }

    private function requireEligibleLink(string $token): StorefrontProductLink
    {
        $link = $this->storefrontProductLinkService->resolveEligibleByToken($token);

        if ($link === null) {
            throw ValidationException::withMessages([
                'token' => ['This product link is invalid or no longer available.'],
            ]);
        }

        $link->loadMissing([
            'reseller.company.owner',
            'product.market.country',
            'product.variants',
        ]);

        return $link;
    }

    private function resolveSelectedVariant(Product $product, ?string $variantUuid): ProductVariant
    {
        $product->loadMissing('variants');

        $sellable = $product->variants
            ->sortBy(fn (ProductVariant $variant) => [(int) $variant->sort_order, (int) $variant->id])
            ->values()
            ->filter(fn (ProductVariant $variant) => $this->productEligibilityService->isVariantSellable($variant))
            ->values();

        if ($sellable->isEmpty()) {
            throw ValidationException::withMessages([
                'product' => ['This product has no eligible variant available for ordering.'],
            ]);
        }

        if ($sellable->count() === 1) {
            return $sellable->first();
        }

        $normalized = trim((string) $variantUuid);
        if ($normalized === '') {
            throw ValidationException::withMessages([
                'variant_uuid' => ['Please select a product variation.'],
            ]);
        }

        $selected = $sellable->first(
            fn (ProductVariant $variant) => (string) $variant->uuid === $normalized
        );

        if ($selected === null) {
            throw ValidationException::withMessages([
                'variant_uuid' => ['The selected product variation is not available.'],
            ]);
        }

        return $selected;
    }

    private function resolveResellerOwner(User $resellerActor): User
    {
        $resellerActor->loadMissing('company.owner');

        $owner = $resellerActor->company?->owner;

        if ($owner !== null) {
            return $owner;
        }

        if ((int) ($resellerActor->company?->owner_user_id ?? 0) === (int) $resellerActor->id) {
            return $resellerActor;
        }

        // Referral links are issued to reseller portal users; fall back to the
        // link actor when owner relation is missing but company context exists.
        if ($resellerActor->company_id !== null) {
            return $resellerActor;
        }

        throw ValidationException::withMessages([
            'token' => ['Unable to resolve the reseller owner for this product link.'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function claimOrLoadSubmission(
        StorefrontProductLink $link,
        string $submissionKey,
        string $fingerprint,
    ): StorefrontCodSubmission {
        $existing = StorefrontCodSubmission::query()
            ->where('submission_key', $submissionKey)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ($existing->request_fingerprint !== $fingerprint) {
                throw ValidationException::withMessages([
                    'submission_key' => ['This submission key was already used with different order details.'],
                ]);
            }

            if ((int) $existing->storefront_product_link_id !== (int) $link->id) {
                throw ValidationException::withMessages([
                    'submission_key' => ['This submission key was already used for a different product link.'],
                ]);
            }

            if ($existing->isCompleted()) {
                return $existing;
            }

            if ($existing->isProcessing() && ! $this->isProcessingStale($existing)) {
                throw ValidationException::withMessages([
                    'submission_key' => ['This order submission is already being processed. Please wait a moment and try again.'],
                ]);
            }

            $existing->forceFill([
                'status' => StorefrontCodSubmission::STATUS_PROCESSING,
                'processing_started_at' => now(),
                'order_id' => null,
            ])->save();

            return $existing;
        }

        try {
            return StorefrontCodSubmission::query()->create([
                'uuid' => UuidService::generate(),
                'submission_key' => $submissionKey,
                'request_fingerprint' => $fingerprint,
                'storefront_product_link_id' => $link->id,
                'order_id' => null,
                'status' => StorefrontCodSubmission::STATUS_PROCESSING,
                'processing_started_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException|QueryException $exception) {
            if (! $this->isUniqueConstraintViolation($exception)) {
                throw $exception;
            }

            // Concurrent insert lost the race; re-enter with the locked winner row.
            $recovered = StorefrontCodSubmission::query()
                ->where('submission_key', $submissionKey)
                ->lockForUpdate()
                ->first();

            if ($recovered === null) {
                throw $exception;
            }

            if ($recovered->request_fingerprint !== $fingerprint) {
                throw ValidationException::withMessages([
                    'submission_key' => ['This submission key was already used with different order details.'],
                ]);
            }

            if ((int) $recovered->storefront_product_link_id !== (int) $link->id) {
                throw ValidationException::withMessages([
                    'submission_key' => ['This submission key was already used for a different product link.'],
                ]);
            }

            if ($recovered->isCompleted()) {
                return $recovered;
            }

            if ($recovered->isProcessing() && ! $this->isProcessingStale($recovered)) {
                throw ValidationException::withMessages([
                    'submission_key' => ['This order submission is already being processed. Please wait a moment and try again.'],
                ]);
            }

            $recovered->forceFill([
                'status' => StorefrontCodSubmission::STATUS_PROCESSING,
                'processing_started_at' => now(),
                'order_id' => null,
            ])->save();

            return $recovered;
        }
    }

    private function isProcessingStale(StorefrontCodSubmission $submission): bool
    {
        $startedAt = $submission->processing_started_at;

        if ($startedAt === null) {
            return true;
        }

        return $startedAt->lte(now()->subSeconds(self::PROCESSING_STALE_SECONDS));
    }

    /**
     * @param  array{
     *     first_name: string,
     *     last_name: string,
     *     phone: string,
     *     phone_secondary: string,
     *     delivery_address: string,
     *     quantity: int,
     *     variant_uuid?: ?string
     * }  $input
     */
    private function requestFingerprint(StorefrontProductLink $link, array $input): string
    {
        return hash('sha256', json_encode([
            'link_id' => (int) $link->id,
            'token' => (string) $link->token,
            'first_name' => mb_strtolower(trim((string) $input['first_name'])),
            'last_name' => mb_strtolower(trim((string) $input['last_name'])),
            'phone' => trim((string) $input['phone']),
            'phone_secondary' => trim((string) $input['phone_secondary']),
            'delivery_address' => trim((string) $input['delivery_address']),
            'quantity' => (int) $input['quantity'],
            'variant_uuid' => trim((string) ($input['variant_uuid'] ?? '')),
        ], JSON_THROW_ON_ERROR));
    }

    private function normalizeSubmissionKey(string $key): string
    {
        $normalized = trim($key);

        if (! preg_match('/^[A-Za-z0-9_-]{32,64}$/', $normalized)) {
            throw ValidationException::withMessages([
                'submission_key' => ['A valid submission key is required.'],
            ]);
        }

        return $normalized;
    }

    private function customerName(string $firstName, string $lastName): string
    {
        $name = trim(trim($firstName).' '.trim($lastName));

        if ($name === '') {
            throw ValidationException::withMessages([
                'first_name' => ['Customer name is required.'],
            ]);
        }

        return $name;
    }

    private function mapCreateException(Throwable $exception): Throwable
    {
        if ($exception instanceof ValidationException) {
            return $exception;
        }

        if ($exception instanceof DuplicateOrderWarningException) {
            return ValidationException::withMessages([
                'phone' => ['A similar dispatched order already exists for this customer and product. Please contact the seller before ordering again.'],
            ]);
        }

        if ($exception instanceof ConflictingCustomerIdentityException) {
            return ValidationException::withMessages([
                'phone' => [
                    'The primary and secondary phone numbers belong to different customers. Order creation was rejected.',
                ],
                'phone_secondary' => [
                    'Conflicting customer identities detected.',
                ],
            ]);
        }

        return $exception;
    }

    private function isUniqueConstraintViolation(Throwable $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        if (! $exception instanceof QueryException) {
            return false;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? '');
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $driverCode === 1062;
    }
}
