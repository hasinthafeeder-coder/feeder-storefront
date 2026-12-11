@extends('layouts.app')

@section('title', ($product['name'] ?? 'Product') . ' | ' . ($brandName ?? 'Feeder'))

@section('content')
    @php
        $product = $product ?? [];
        $productName = $product['name'] ?? 'Product';
        $currency = $product['currency'] ?? 'Rs.';
        $price = (float) ($product['price'] ?? 0);
        $compareAt = $product['compare_at_price'] ?? null;
        $images = $product['images'] ?? [asset('assets/images/product-details1.jpg')];
        $highlights = $product['highlights'] ?? [];
        $orderable = (bool) ($product['orderable'] ?? false);
        $token = (string) ($product['token'] ?? '');
        $currencyPrefix = $currency;
        $variants = $product['variants'] ?? [];
        $requiresVariantSelection = (bool) ($product['requires_variant_selection'] ?? false);
        $defaultVariantUuid = $product['default_variant_uuid'] ?? ($variants[0]['uuid'] ?? null);
        $selectedVariantUuid = old('variant_uuid', $requiresVariantSelection ? null : $defaultVariantUuid);
        $maxQuantity = 2;
        $courierCharge = (float) ($product['courier_charge'] ?? 0);
        $courierFirstKgFee = (float) ($product['courier_first_kg_fee'] ?? $courierCharge);
        $courierAdditionalKgFee = (float) ($product['courier_additional_kg_fee'] ?? 0);
        $selectedQuantity = (int) old('quantity', 1);
        $productSubtotal = round($price * $selectedQuantity, 2);
        $orderTotal = round($productSubtotal + $courierCharge, 2);

        $imageUrl = static function (string $image): string {
            if (str_starts_with($image, 'http://') || str_starts_with($image, 'https://') || str_starts_with($image, '/')) {
                return $image;
            }

            return asset($image);
        };

        $formattedPrice = $currency . ' ' . number_format($price, 2);
        $formattedCompare = $compareAt !== null
            ? $currency . ' ' . number_format((float) $compareAt, 2)
            : null;
        $formatMoney = static fn (float $amount): string => $currency . ' ' . number_format($amount, 2);
    @endphp

    <div class="main-content-container overflow-hidden mb-3 mb-md-4">
        {{-- Flash success (shown only after real backend order creation) --}}
        @if (session('success'))
            <div class="alert alert-success border-0 rounded-10 mb-3 mb-md-4" role="alert">
                <div class="d-flex align-items-start gap-2">
                    <i class="ri-checkbox-circle-line fs-20 mt-1"></i>
                    <div>
                        <strong class="d-block mb-1">Order placed successfully</strong>
                        <span class="fs-14">{{ session('success') }}</span>
                    </div>
                </div>
            </div>
        @endif

        @if (! $orderable)
            <div class="alert alert-warning border-0 rounded-10 mb-3 mb-md-4" role="status">
                <div class="d-flex align-items-start gap-2">
                    <i class="ri-information-line fs-20 mt-1"></i>
                    <div>
                        <strong class="d-block mb-1">Unavailable for online ordering</strong>
                        <span class="fs-14">This product cannot be ordered online because a valid selling price is not available for this link.</span>
                    </div>
                </div>
            </div>
        @endif

        <div class="card bg-white p-3 p-md-4 rounded-10 border border-white mb-3 mb-md-4">
            <div class="row align-items-start g-4">
                <div class="col-lg-6 product-gallery-col">
                    <div class="product-gallery">
                        <div class="tab-content mb-3" id="productGalleryContent">
                            @foreach ($images as $index => $image)
                                <div class="tab-pane fade {{ $index === 0 ? 'show active' : '' }}"
                                    id="gallery-{{ $index }}-pane"
                                    role="tabpanel"
                                    aria-labelledby="gallery-{{ $index }}-tab"
                                    tabindex="0">
                                    <img src="{{ $imageUrl($image) }}"
                                        class="rounded-10 gallery-main w-100"
                                        alt="{{ $productName }} image {{ $index + 1 }}">
                                </div>
                            @endforeach
                        </div>

                        <ul class="nav nav-tabs border-0 gallery-thumbs" id="productGalleryTabs" role="tablist">
                            @foreach ($images as $index => $image)
                                <li class="nav-item" role="presentation">
                                    <button
                                        class="nav-link p-0 border-0 {{ $index === 0 ? 'active' : '' }}"
                                        id="gallery-{{ $index }}-tab"
                                        data-bs-toggle="tab"
                                        data-bs-target="#gallery-{{ $index }}-pane"
                                        type="button"
                                        role="tab"
                                        aria-controls="gallery-{{ $index }}-pane"
                                        aria-selected="{{ $index === 0 ? 'true' : 'false' }}">
                                        <img src="{{ $imageUrl($image) }}"
                                            class="rounded-10"
                                            alt="{{ $productName }} thumbnail {{ $index + 1 }}">
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="product-details-content">
                        <h1 class="mb-2 fs-26 fw-semibold">{{ $productName }}</h1>

                        <div class="d-flex align-items-baseline flex-wrap gap-2 mb-3">
                            <span class="product-price fs-26 fw-semibold text-secondary" id="display-product-price">{{ $formattedPrice }}</span>
                            @if ($formattedCompare !== null)
                                <del class="fs-15 text-body fw-normal">{{ $formattedCompare }}</del>
                            @endif
                        </div>

                        <p class="fs-15 text-body mb-3" style="line-height: 1.7;">
                            {{ $product['short_description'] ?? '' }}
                        </p>

                        @if ($highlights !== [])
                            <ul class="product-highlights p-0 mb-3 list-unstyled">
                                @foreach ($highlights as $highlight)
                                    <li class="d-flex align-items-start">
                                        <i class="ri-checkbox-circle-fill text-success me-2 mt-1"></i>
                                        <span class="fs-15">{{ $highlight }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        <ul class="product-meta-list p-0 mb-4 list-unstyled">
                            <li class="d-flex align-items-center fs-15 mb-2">
                                <span class="text-secondary me-2">Warranty:</span>
                                <span>{{ $product['warranty'] ?? '—' }}</span>
                            </li>
                            <li class="d-flex align-items-center fs-15 mb-2">
                                <span class="text-secondary me-2">SKU:</span>
                                <span id="display-product-sku">{{ $product['sku'] ?? '—' }}</span>
                            </li>
                            <li class="d-flex align-items-center fs-15 mb-0">
                                <span class="text-secondary me-2">Availability:</span>
                                <span id="display-product-availability"
                                    class="{{ ($product['availability'] ?? '') === 'In stock' ? 'text-success' : 'text-danger' }}">
                                    {{ $product['availability'] ?? 'Unavailable' }}
                                </span>
                            </li>
                        </ul>

                        <div class="mb-1">
                            <label class="form-label fs-14 fw-medium text-secondary mb-2" for="quantity">Quantity (max {{ $maxQuantity }})</label>
                            <div class="d-inline-flex align-items-center quantity-selector bg-light"
                                id="quantity-selector"
                                data-unit-price="{{ $price }}"
                                data-unit-weight="{{ $variants[0]['weight'] ?? 0 }}"
                                data-currency-prefix="{{ $currencyPrefix }}"
                                data-max-quantity="{{ $maxQuantity }}"
                                data-courier-first-kg="{{ $courierFirstKgFee }}"
                                data-courier-additional-kg="{{ $courierAdditionalKgFee }}">
                                <button type="button"
                                    class="plus-minus"
                                    data-qty-action="decrement"
                                    aria-label="Decrease quantity">−</button>
                                <span class="quantity-value" data-qty-display>{{ $selectedQuantity }}</span>
                                <button type="button"
                                    class="plus-minus"
                                    data-qty-action="increment"
                                    aria-label="Increase quantity">+</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card bg-white p-3 p-md-4 rounded-10 border border-white mb-3 mb-md-4 cod-order-card">
            <div class="d-flex align-items-start justify-content-between flex-wrap gap-2 mb-3">
                <div>
                    <h2 class="fs-20 fw-semibold mb-1">Order with Cash on Delivery</h2>
                    <p class="fs-14 text-body mb-0" data-cod-step-copy>Enter your details below. Pay when your order arrives.</p>
                </div>
                <span class="storefront-badge">
                    <i class="ri-secure-payment-line"></i>
                    No advance payment
                </span>
            </div>

            @if ($errors->any())
                <div class="alert alert-danger border-0 rounded-10 mb-3" role="alert">
                    <strong class="d-block mb-1">Please fix the errors below</strong>
                    <ul class="mb-0 ps-3">
                        @foreach ($errors->all() as $error)
                            <li class="fs-14">{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form id="cod-order-form"
                method="POST"
                action="{{ $token !== '' ? route('storefront.orders.store', ['token' => $token]) : url('/') }}"
                class="needs-validation"
                data-orderable="{{ $orderable ? '1' : '0' }}"
                data-product-name="{{ $productName }}"
                novalidate>
                @csrf

                <input type="hidden" name="quantity" id="quantity" value="{{ $selectedQuantity }}" min="1" max="{{ $maxQuantity }}">
                <input type="hidden" name="product_sku" id="order-product-sku" value="{{ $product['sku'] ?? '' }}">
                <input type="hidden" name="storefront_token" value="{{ $token }}">
                <input type="hidden" name="submission_key" id="submission_key" value="{{ old('submission_key') }}">
                <input type="hidden"
                    name="variant_uuid"
                    id="order-variant-uuid"
                    value="{{ $selectedVariantUuid }}">

                <div class="order-totals-panel mb-3" id="order-totals-panel">
                    <div class="order-summary-row">
                        <span class="fs-15 text-body">
                            Product subtotal
                            <span class="text-secondary">(<span id="order-summary-qty">{{ $selectedQuantity }}</span> × {{ $productName }})</span>
                        </span>
                        <strong class="fs-15 text-secondary" id="order-summary-subtotal">{{ $formatMoney($productSubtotal) }}</strong>
                    </div>
                    <div class="order-summary-row">
                        <span class="fs-15 text-body">Courier charge</span>
                        <strong class="fs-15 text-secondary" id="order-summary-courier">{{ $formatMoney($courierCharge) }}</strong>
                    </div>
                    <div class="order-summary-row order-summary-total-row">
                        <span class="fs-15 fw-semibold text-secondary">Total order value</span>
                        <strong class="fs-16 text-secondary" id="order-summary-total">{{ $formatMoney($orderTotal) }}</strong>
                    </div>
                </div>

                <div data-cod-step="details">
                    @if ($requiresVariantSelection)
                        <div class="mb-3">
                            <label class="form-label">Variation <span class="text-danger">*</span></label>
                            <div class="d-flex flex-wrap gap-2">
                                @foreach ($variants as $variantOption)
                                    <div class="form-check">
                                        <input class="form-check-input storefront-variant-input"
                                            type="radio"
                                            name="variant_uuid_form"
                                            id="variant-form-{{ $variantOption['uuid'] }}"
                                            value="{{ $variantOption['uuid'] }}"
                                            data-price="{{ $variantOption['price'] }}"
                                            data-weight="{{ $variantOption['weight'] ?? 0 }}"
                                            data-sku="{{ $variantOption['sku'] }}"
                                            data-availability="{{ $variantOption['availability'] }}"
                                            data-label="{{ $variantOption['label'] }}"
                                            @checked((string) $selectedVariantUuid === (string) $variantOption['uuid'])
                                            required>
                                        <label class="form-check-label"
                                            for="variant-form-{{ $variantOption['uuid'] }}">
                                            {{ $variantOption['label'] }}
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                            @error('variant_uuid')
                                <div class="text-danger fs-13 mt-1">{{ $message }}</div>
                            @enderror
                        </div>
                    @endif

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="first_name" class="form-label">First name <span class="text-danger">*</span></label>
                            <input type="text"
                                class="form-control @error('first_name') is-invalid @enderror"
                                id="first_name"
                                name="first_name"
                                value="{{ old('first_name') }}"
                                placeholder="e.g. Kasun"
                                autocomplete="given-name"
                                required
                                maxlength="80">
                            <div class="invalid-feedback">
                                @error('first_name')
                                    {{ $message }}
                                @else
                                    Please enter your first name.
                                @enderror
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label for="last_name" class="form-label">Last name <span class="text-danger">*</span></label>
                            <input type="text"
                                class="form-control @error('last_name') is-invalid @enderror"
                                id="last_name"
                                name="last_name"
                                value="{{ old('last_name') }}"
                                placeholder="e.g. Perera"
                                autocomplete="family-name"
                                required
                                maxlength="80">
                            <div class="invalid-feedback">
                                @error('last_name')
                                    {{ $message }}
                                @else
                                    Please enter your last name.
                                @enderror
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label for="phone" class="form-label">Phone number <span class="text-danger">*</span></label>
                            <input type="tel"
                                class="form-control @error('phone') is-invalid @enderror"
                                id="phone"
                                name="phone"
                                value="{{ old('phone') }}"
                                placeholder="e.g. 0712345678"
                                autocomplete="tel"
                                inputmode="numeric"
                                required
                                pattern="\d{10}"
                                maxlength="10"
                                data-phone-digits="10">
                            <div class="invalid-feedback">
                                @error('phone')
                                    {{ $message }}
                                @else
                                    Phone number must be exactly 10 digits.
                                @enderror
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label for="phone_secondary" class="form-label">Alternate phone number <span class="text-danger">*</span></label>
                            <input type="tel"
                                class="form-control @error('phone_secondary') is-invalid @enderror"
                                id="phone_secondary"
                                name="phone_secondary"
                                value="{{ old('phone_secondary') }}"
                                placeholder="e.g. 0771234567"
                                autocomplete="tel"
                                inputmode="numeric"
                                required
                                pattern="\d{10}"
                                maxlength="10"
                                data-phone-digits="10">
                            <div class="invalid-feedback">
                                @error('phone_secondary')
                                    {{ $message }}
                                @else
                                    Alternate phone number must be exactly 10 digits.
                                @enderror
                            </div>
                        </div>

                        <div class="col-12">
                            <label for="delivery_address" class="form-label">Delivery address <span class="text-danger">*</span></label>
                            <textarea
                                class="form-control @error('delivery_address') is-invalid @enderror"
                                id="delivery_address"
                                name="delivery_address"
                                rows="3"
                                placeholder="House/apartment, street, city"
                                autocomplete="street-address"
                                required
                                maxlength="500"
                                data-max-digits="5">{{ old('delivery_address') }}</textarea>
                            <div class="invalid-feedback">
                                @error('delivery_address')
                                    {{ $message }}
                                @else
                                    Delivery address may contain at most 5 numeric digits.
                                @enderror
                            </div>
                        </div>
                    </div>

                    <div class="d-flex flex-column flex-sm-row align-items-stretch align-items-sm-center gap-2 mt-4">
                        <button type="button"
                            class="btn btn-primary text-white cod-continue-btn"
                            data-cod-continue
                            @disabled(! $orderable)>
                            <span class="btn-label">{{ $orderable ? 'Continue' : 'Unavailable to order' }}</span>
                        </button>
                        <span class="fs-13 text-body text-sm-start text-center">
                            Review your order before confirming. No payment is taken online.
                        </span>
                    </div>
                </div>

                <div data-cod-step="review" class="d-none">
                    <div class="cod-review-panel mb-3">
                        <h3 class="fs-16 fw-semibold mb-3">Order review</h3>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Product</div>
                                <div class="fs-15" id="review-product-name">{{ $productName }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Variation</div>
                                <div class="fs-15" id="review-variant-label">—</div>
                            </div>
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Quantity</div>
                                <div class="fs-15" id="review-quantity">{{ $selectedQuantity }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Selling price</div>
                                <div class="fs-15" id="review-unit-price">{{ $formattedPrice }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Product subtotal</div>
                                <div class="fs-15" id="review-subtotal">{{ $formatMoney($productSubtotal) }}</div>
                            </div>
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Courier charge</div>
                                <div class="fs-15" id="review-courier">{{ $formatMoney($courierCharge) }}</div>
                            </div>
                            <div class="col-12">
                                <div class="fs-13 text-secondary mb-1">Total order value</div>
                                <div class="fs-18 fw-semibold text-secondary" id="review-total">{{ $formatMoney($orderTotal) }}</div>
                            </div>
                        </div>

                        <hr class="my-3">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Customer</div>
                                <div class="fs-15" id="review-customer-name"></div>
                            </div>
                            <div class="col-md-6">
                                <div class="fs-13 text-secondary mb-1">Phone numbers</div>
                                <div class="fs-15" id="review-phones"></div>
                            </div>
                            <div class="col-12">
                                <div class="fs-13 text-secondary mb-1">Delivery address</div>
                                <div class="fs-15" id="review-address" style="white-space: pre-line;"></div>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex flex-column flex-sm-row align-items-stretch align-items-sm-center gap-2 mt-2">
                        <button type="button"
                            class="btn btn-light border cod-back-btn"
                            data-cod-back>
                            Back
                        </button>
                        <button type="submit"
                            class="btn btn-primary text-white cod-submit-btn"
                            data-cod-submit
                            @disabled(! $orderable)>
                            <span class="spinner-border btn-spinner text-white d-none me-2" role="status" aria-hidden="true"></span>
                            <span class="btn-label">Confirm Order</span>
                        </button>
                        <span class="fs-13 text-body text-sm-start text-center">
                            By confirming, you agree to be contacted for delivery confirmation.
                        </span>
                    </div>
                </div>
            </form>
        </div>

        @php
            $descriptions = $product['descriptions'] ?? [];
        @endphp

        <div class="card bg-white p-3 p-md-4 rounded-10 border border-white mb-0">
            <h2 class="fs-18 fw-semibold mb-3">Product description</h2>

            @if ($descriptions !== [])
                <div class="product-description-languages d-flex flex-column gap-3 mb-3">
                    @foreach ($descriptions as $index => $descriptionBlock)
                        <section class="product-description-language {{ $index < count($descriptions) - 1 ? 'pb-3 border-bottom' : '' }}"
                            lang="{{ $descriptionBlock['code'] }}">
                            <h3 class="fs-15 fw-semibold text-secondary mb-2">{{ $descriptionBlock['label'] }}</h3>
                            <p class="fs-15 text-body mb-0" style="line-height: 1.75; white-space: pre-line;">{{ $descriptionBlock['text'] }}</p>
                        </section>
                    @endforeach
                </div>
            @else
                <p class="fs-15 text-body mb-3" style="line-height: 1.75;">
                    {{ $product['description'] ?? '' }}
                </p>
            @endif

            <ul class="p-0 mb-0 list-unstyled">
                <li class="d-flex align-items-center mb-2">
                    <span class="d-block bg-info rounded-circle flex-shrink-0" style="width: 6px; height: 6px;"></span>
                    <span class="ms-2 fs-15">{{ $product['warranty'] ?? 'Warranty' }} included</span>
                </li>
                <li class="d-flex align-items-center mb-2">
                    <span class="d-block bg-info rounded-circle flex-shrink-0" style="width: 6px; height: 6px;"></span>
                    <span class="ms-2 fs-15">Cash on delivery available island-wide</span>
                </li>
                <li class="d-flex align-items-center mb-0">
                    <span class="d-block bg-info rounded-circle flex-shrink-0" style="width: 6px; height: 6px;"></span>
                    <span class="ms-2 fs-15">Easy returns within 7 days for unused items</span>
                </li>
            </ul>
        </div>
    </div>
@endsection
