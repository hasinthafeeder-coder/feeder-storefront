/**
 * Feeder storefront — quantity, variants, totals, and two-step COD checkout.
 */
(function () {
    'use strict';

    function createSubmissionKey() {
        const bytes = new Uint8Array(32);
        window.crypto.getRandomValues(bytes);
        return Array.from(bytes, function (byte) {
            return byte.toString(16).padStart(2, '0');
        }).join('');
    }

    function digitsOnly(value) {
        return String(value || '').replace(/\D+/g, '');
    }

    function countDigits(value) {
        return (String(value || '').match(/\d/g) || []).length;
    }

    function calculateCourierFee(firstKgFee, additionalKgFee, weightKg) {
        const weight = Math.max(0, Number(weightKg) || 0);
        const first = Math.max(0, Number(firstKgFee) || 0);
        const additional = Math.max(0, Number(additionalKgFee) || 0);

        if (weight <= 0) {
            return Math.round(first * 100) / 100;
        }

        const additionalUnits = Math.ceil(Math.max(0, weight - 1));
        return Math.round((first + (additionalUnits * additional)) * 100) / 100;
    }

    function initQuantitySelector() {
        const root = document.getElementById('quantity-selector');
        if (!root) {
            return;
        }

        const decrementBtn = root.querySelector('[data-qty-action="decrement"]');
        const incrementBtn = root.querySelector('[data-qty-action="increment"]');
        const countDisplay = root.querySelector('[data-qty-display]');
        const quantityInput = document.getElementById('quantity');
        const summaryQty = document.getElementById('order-summary-qty');
        const summarySubtotal = document.getElementById('order-summary-subtotal');
        const summaryCourier = document.getElementById('order-summary-courier');
        const summaryTotal = document.getElementById('order-summary-total');
        const currencyPrefix = root.dataset.currencyPrefix || 'Rs.';
        const maxQuantity = Math.max(1, parseInt(root.dataset.maxQuantity || '2', 10));
        const firstKgFee = Number(root.dataset.courierFirstKg || 0);
        const additionalKgFee = Number(root.dataset.courierAdditionalKg || 0);

        let unitPrice = Number(root.dataset.unitPrice || 0);
        let unitWeight = Number(root.dataset.unitWeight || 0);
        let count = Math.max(1, Math.min(maxQuantity, parseInt(quantityInput?.value || countDisplay?.textContent || '1', 10)));

        function formatMoney(amount) {
            return currencyPrefix + ' ' + amount.toLocaleString('en-LK', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            });
        }

        function sync() {
            const subtotal = Math.round(unitPrice * count * 100) / 100;
            const courier = calculateCourierFee(firstKgFee, additionalKgFee, unitWeight * count);
            const total = Math.round((subtotal + courier) * 100) / 100;

            if (countDisplay) {
                countDisplay.textContent = String(count);
            }
            if (quantityInput) {
                quantityInput.value = String(count);
            }
            if (summaryQty) {
                summaryQty.textContent = String(count);
            }
            if (summarySubtotal) {
                summarySubtotal.textContent = formatMoney(subtotal);
            }
            if (summaryCourier) {
                summaryCourier.textContent = formatMoney(courier);
            }
            if (summaryTotal) {
                summaryTotal.textContent = formatMoney(total);
            }

            const displayPrice = document.getElementById('display-product-price');
            if (displayPrice && unitPrice > 0) {
                displayPrice.textContent = formatMoney(unitPrice);
            }

            const reviewQuantity = document.getElementById('review-quantity');
            const reviewUnitPrice = document.getElementById('review-unit-price');
            const reviewSubtotal = document.getElementById('review-subtotal');
            const reviewCourier = document.getElementById('review-courier');
            const reviewTotal = document.getElementById('review-total');

            if (reviewQuantity) {
                reviewQuantity.textContent = String(count);
            }
            if (reviewUnitPrice) {
                reviewUnitPrice.textContent = formatMoney(unitPrice);
            }
            if (reviewSubtotal) {
                reviewSubtotal.textContent = formatMoney(subtotal);
            }
            if (reviewCourier) {
                reviewCourier.textContent = formatMoney(courier);
            }
            if (reviewTotal) {
                reviewTotal.textContent = formatMoney(total);
            }
        }

        decrementBtn?.addEventListener('click', function () {
            if (count > 1) {
                count -= 1;
                sync();
            }
        });

        incrementBtn?.addEventListener('click', function () {
            if (count < maxQuantity) {
                count += 1;
                sync();
            }
        });

        root.setUnitPrice = function (price) {
            unitPrice = Number(price || 0);
            root.dataset.unitPrice = String(unitPrice);
            sync();
        };

        root.setUnitWeight = function (weight) {
            unitWeight = Number(weight || 0);
            root.dataset.unitWeight = String(unitWeight);
            sync();
        };

        sync();
    }

    function initVariantSelection() {
        const hiddenVariantInput = document.getElementById('order-variant-uuid');
        const skuInput = document.getElementById('order-product-sku');
        const skuDisplay = document.getElementById('display-product-sku');
        const availabilityDisplay = document.getElementById('display-product-availability');
        const quantityRoot = document.getElementById('quantity-selector');
        const reviewVariantLabel = document.getElementById('review-variant-label');
        const inputs = document.querySelectorAll('.storefront-variant-input');

        if (!inputs.length) {
            if (reviewVariantLabel) {
                reviewVariantLabel.textContent = 'Default';
            }
            return;
        }

        function applyVariant(input) {
            if (!input) {
                return;
            }

            const uuid = input.value;
            const price = input.dataset.price;
            const weight = input.dataset.weight;
            const sku = input.dataset.sku || '';
            const availability = input.dataset.availability || '';
            const label = input.dataset.label || input.nextElementSibling?.textContent?.trim() || '—';

            if (hiddenVariantInput) {
                hiddenVariantInput.value = uuid;
            }

            document.querySelectorAll('.storefront-variant-input').forEach(function (el) {
                el.checked = el.value === uuid;
            });

            if (skuInput) {
                skuInput.value = sku;
            }
            if (skuDisplay) {
                skuDisplay.textContent = sku || '—';
            }
            if (availabilityDisplay) {
                availabilityDisplay.textContent = availability || 'Unavailable';
                availabilityDisplay.classList.toggle('text-success', availability === 'In stock');
                availabilityDisplay.classList.toggle('text-danger', availability !== 'In stock');
            }
            if (quantityRoot && typeof quantityRoot.setUnitPrice === 'function') {
                quantityRoot.setUnitPrice(price);
            }
            if (quantityRoot && typeof quantityRoot.setUnitWeight === 'function') {
                quantityRoot.setUnitWeight(weight);
            }
            if (reviewVariantLabel) {
                reviewVariantLabel.textContent = label;
            }
        }

        inputs.forEach(function (input) {
            input.addEventListener('change', function () {
                if (input.checked) {
                    applyVariant(input);
                }
            });
        });

        const checked = document.querySelector('.storefront-variant-input:checked');
        if (checked) {
            applyVariant(checked);
        }
    }

    function markInvalid(field, message) {
        if (!field) {
            return;
        }

        field.classList.add('is-invalid');
        const feedback = field.parentElement?.querySelector('.invalid-feedback');
        if (feedback && message) {
            feedback.textContent = message;
        }
    }

    function clearInvalid(field) {
        field?.classList.remove('is-invalid');
    }

    function validateDetailsStep(form) {
        let valid = true;
        form.classList.add('was-validated');

        const quantityInput = document.getElementById('quantity');
        const quantity = parseInt(quantityInput?.value || '0', 10);
        if (!Number.isInteger(quantity) || quantity < 1 || quantity > 2) {
            valid = false;
        }

        const hiddenVariantInput = document.getElementById('order-variant-uuid');
        const requiresVariant = document.querySelectorAll('#cod-order-form .storefront-variant-input').length > 1;
        if (requiresVariant && !hiddenVariantInput?.value) {
            valid = false;
        }

        ['first_name', 'last_name'].forEach(function (id) {
            const field = document.getElementById(id);
            if (!field || !String(field.value || '').trim()) {
                markInvalid(field, 'This field is required.');
                valid = false;
            } else {
                clearInvalid(field);
            }
        });

        ['phone', 'phone_secondary'].forEach(function (id) {
            const field = document.getElementById(id);
            const digits = digitsOnly(field?.value);
            if (field) {
                field.value = digits;
            }
            if (digits.length !== 10) {
                markInvalid(field, 'Phone number must be exactly 10 digits.');
                valid = false;
            } else {
                clearInvalid(field);
            }
        });

        const phone = document.getElementById('phone');
        const phoneSecondary = document.getElementById('phone_secondary');
        if (phone && phoneSecondary && phone.value && phone.value === phoneSecondary.value) {
            markInvalid(phoneSecondary, 'Alternate phone number must be different from the primary phone number.');
            valid = false;
        }

        const address = document.getElementById('delivery_address');
        const addressValue = String(address?.value || '').trim();
        if (!addressValue) {
            markInvalid(address, 'Please enter your delivery address.');
            valid = false;
        } else if (countDigits(addressValue) > 5) {
            markInvalid(address, 'Delivery address may contain at most 5 numeric digits.');
            valid = false;
        } else {
            clearInvalid(address);
        }

        if (!form.checkValidity()) {
            valid = false;
        }

        return valid;
    }

    function fillReview(form) {
        const firstName = String(document.getElementById('first_name')?.value || '').trim();
        const lastName = String(document.getElementById('last_name')?.value || '').trim();
        const phone = String(document.getElementById('phone')?.value || '').trim();
        const phoneSecondary = String(document.getElementById('phone_secondary')?.value || '').trim();
        const address = String(document.getElementById('delivery_address')?.value || '').trim();

        const customerName = document.getElementById('review-customer-name');
        const phones = document.getElementById('review-phones');
        const addressEl = document.getElementById('review-address');
        const productName = document.getElementById('review-product-name');

        if (customerName) {
            customerName.textContent = (firstName + ' ' + lastName).trim();
        }
        if (phones) {
            phones.textContent = phone + (phoneSecondary ? ' / ' + phoneSecondary : '');
        }
        if (addressEl) {
            addressEl.textContent = address;
        }
        if (productName && form.dataset.productName) {
            productName.textContent = form.dataset.productName;
        }

        const checkedVariant = document.querySelector('.storefront-variant-input:checked');
        const reviewVariantLabel = document.getElementById('review-variant-label');
        if (reviewVariantLabel) {
            if (checkedVariant) {
                reviewVariantLabel.textContent = checkedVariant.dataset.label
                    || checkedVariant.nextElementSibling?.textContent?.trim()
                    || '—';
            } else if (!document.querySelectorAll('.storefront-variant-input').length) {
                reviewVariantLabel.textContent = 'Default';
            }
        }
    }

    function showStep(step) {
        const details = document.querySelector('[data-cod-step="details"]');
        const review = document.querySelector('[data-cod-step="review"]');
        const copy = document.querySelector('[data-cod-step-copy]');

        if (step === 'review') {
            details?.classList.add('d-none');
            review?.classList.remove('d-none');
            if (copy) {
                copy.textContent = 'Confirm the details below to place your cash on delivery order.';
            }
            return;
        }

        details?.classList.remove('d-none');
        review?.classList.add('d-none');
        if (copy) {
            copy.textContent = 'Enter your details below. Pay when your order arrives.';
        }
    }

    function initCodForm() {
        const form = document.getElementById('cod-order-form');
        if (!form) {
            return;
        }

        const submitBtn = form.querySelector('[data-cod-submit]');
        const continueBtn = form.querySelector('[data-cod-continue]');
        const backBtn = form.querySelector('[data-cod-back]');
        const spinner = submitBtn?.querySelector('.btn-spinner');
        const btnLabel = submitBtn?.querySelector('.btn-label');
        const submissionKeyInput = document.getElementById('submission_key');
        const orderable = form.dataset.orderable === '1';
        let reviewReady = false;

        if (!orderable) {
            return;
        }

        if (submissionKeyInput && !submissionKeyInput.value) {
            submissionKeyInput.value = createSubmissionKey();
        }

        ['phone', 'phone_secondary'].forEach(function (id) {
            const field = document.getElementById(id);
            field?.addEventListener('input', function () {
                field.value = digitsOnly(field.value).slice(0, 10);
            });
        });

        continueBtn?.addEventListener('click', function () {
            if (!validateDetailsStep(form)) {
                return;
            }

            fillReview(form);
            reviewReady = true;
            showStep('review');
        });

        backBtn?.addEventListener('click', function () {
            reviewReady = false;
            showStep('details');
            if (submitBtn) {
                submitBtn.disabled = false;
            }
            if (spinner) {
                spinner.classList.add('d-none');
            }
            if (btnLabel) {
                btnLabel.textContent = 'Confirm Order';
            }
        });

        form.addEventListener('submit', function (event) {
            if (!reviewReady) {
                event.preventDefault();
                if (validateDetailsStep(form)) {
                    fillReview(form);
                    reviewReady = true;
                    showStep('review');
                }
                return;
            }

            if (!validateDetailsStep(form)) {
                event.preventDefault();
                reviewReady = false;
                showStep('details');
                return;
            }

            if (submissionKeyInput && !submissionKeyInput.value) {
                submissionKeyInput.value = createSubmissionKey();
            }

            if (submitBtn) {
                submitBtn.disabled = true;
            }
            if (spinner) {
                spinner.classList.remove('d-none');
            }
            if (btnLabel) {
                btnLabel.textContent = 'Submitting…';
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initQuantitySelector();
        initVariantSelection();
        initCodForm();
    });
})();
