<?php

namespace App\Http\Requests\Storefront;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreCodOrderRequest extends FormRequest
{
    public const MAX_QUANTITY = 2;

    public const PHONE_DIGITS = 10;

    public const ADDRESS_MAX_NUMERIC_DIGITS = 5;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'submission_key' => ['required', 'string', 'min:32', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'phone' => ['required', 'string', 'regex:/^\d{10}$/'],
            'phone_secondary' => ['required', 'string', 'regex:/^\d{10}$/', 'different:phone'],
            'delivery_address' => ['required', 'string', 'max:500'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
            'variant_uuid' => ['nullable', 'string', 'max:64'],
            // Browser-supplied commercial fields are ignored by the service.
            'product_sku' => ['nullable', 'string', 'max:100'],
            'storefront_token' => ['nullable', 'string', 'max:16'],
            'unit_selling_price' => ['prohibited'],
            'selected_selling_price' => ['prohibited'],
            'product_id' => ['prohibited'],
            'reseller_id' => ['prohibited'],
            'supplier_id' => ['prohibited'],
            'product_variant_id' => ['prohibited'],
            'source' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Phone number must be exactly 10 digits.',
            'phone_secondary.regex' => 'Alternate phone number must be exactly 10 digits.',
            'phone_secondary.different' => 'Alternate phone number must be different from the primary phone number.',
        ];
    }

    /**
     * @return array{
     *     submission_key: string,
     *     first_name: string,
     *     last_name: string,
     *     phone: string,
     *     phone_secondary: string,
     *     delivery_address: string,
     *     quantity: int,
     *     variant_uuid: ?string
     * }
     */
    public function orderInput(): array
    {
        $validated = $this->validated();

        return [
            'submission_key' => trim((string) $validated['submission_key']),
            'first_name' => trim((string) $validated['first_name']),
            'last_name' => trim((string) $validated['last_name']),
            'phone' => trim((string) $validated['phone']),
            'phone_secondary' => trim((string) $validated['phone_secondary']),
            'delivery_address' => trim((string) $validated['delivery_address']),
            'quantity' => (int) $validated['quantity'],
            'variant_uuid' => filled($validated['variant_uuid'] ?? null)
                ? trim((string) $validated['variant_uuid'])
                : null,
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $address = trim((string) $this->input('delivery_address', ''));

            if ($address === '') {
                return;
            }

            $digitCount = preg_match_all('/\d/', $address) ?: 0;

            if ($digitCount > self::ADDRESS_MAX_NUMERIC_DIGITS) {
                $validator->errors()->add(
                    'delivery_address',
                    'Delivery address may contain at most '.self::ADDRESS_MAX_NUMERIC_DIGITS.' numeric digits.'
                );
            }
        });
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'first_name' => trim((string) $this->input('first_name', '')),
            'last_name' => trim((string) $this->input('last_name', '')),
            'phone' => $this->digitsOnly((string) $this->input('phone', '')),
            'phone_secondary' => $this->digitsOnly((string) $this->input('phone_secondary', '')),
            'delivery_address' => trim((string) $this->input('delivery_address', '')),
            'submission_key' => trim((string) $this->input('submission_key', '')),
            'variant_uuid' => trim((string) $this->input('variant_uuid', '')),
        ]);
    }

    private function digitsOnly(string $value): string
    {
        return preg_replace('/\D+/', '', trim($value)) ?? '';
    }
}
