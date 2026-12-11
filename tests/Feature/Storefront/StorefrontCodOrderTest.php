<?php

namespace Tests\Feature\Storefront;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\OrderSource;
use Feeder\Core\Enums\OrderStatus;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\Courier;
use Feeder\Core\Models\CourierMarketPricing;
use Feeder\Core\Models\CourierService;
use Feeder\Core\Models\Order;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductDescription;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\ResellerSupplierAssignment;
use Feeder\Core\Models\StorefrontCodSubmission;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Order\OrderService;
use Feeder\Core\Services\Storefront\StorefrontProductLinkService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class StorefrontCodOrderTest extends TestCase
{
    use SetsUpMarketData;
    use UsesMysqlTestDatabase;

    private StorefrontProductLinkService $links;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpMysqlTestDatabase();
        $this->seedMarketLookups();
        $this->ensureStorefrontSchema();
        $this->ensureCodSubmissionSchema();

        $this->links = app(StorefrontProductLinkService::class);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_successful_cod_order_is_pending_web_and_attributed_to_reseller(): void
    {
        [$reseller, $product, $link] = $this->eligibleLinkedProduct('WEB COD Product', priceLocked: true);
        $payload = $this->validPayload();

        $response = $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload);

        $order = Order::query()->where('primary_phone_snapshot', $payload['phone'])->latest('id')->first();
        $this->assertNotNull($order);
        $response->assertRedirect(route('storefront.product.show', ['token' => $link->token]));
        $response->assertSessionHas('success');

        $this->assertSame(OrderStatus::PENDING, $order->status);
        $this->assertSame(OrderSource::WEB, $order->source);
        $this->assertSame((int) $reseller->id, (int) $order->reseller_id);
        $this->assertSame((int) $reseller->company_id, (int) $order->reseller_company_id);
        $this->assertSame((int) $product->supplier_id, (int) $order->supplier_id);
        $this->assertSame((int) $reseller->id, (int) $order->created_by);
        $this->assertNull($order->cca_id);
        $this->assertFalse((bool) $order->available_in_pool);
        $this->assertSame('Kasun Perera', $order->customer_name_snapshot);
        $this->assertSame('2500.00', (string) $order->items_subtotal);
        $this->assertCount(1, $order->items);
        $this->assertSame('2500.00', (string) $order->items->first()->unit_selling_price);
        $this->assertDatabaseHas('storefront_cod_submissions', [
            'submission_key' => $payload['submission_key'],
            'order_id' => $order->id,
            'status' => StorefrontCodSubmission::STATUS_COMPLETED,
        ]);
    }

    public function test_storefront_uses_admin_flat_courier_service_charge_not_market_first_kg_fee(): void
    {
        [$reseller, $product, $link] = $this->eligibleLinkedProduct('Flat Courier Product', priceLocked: true);

        $courier = Courier::query()->create([
            'code' => 'FLAT'.strtoupper(Str::random(4)),
            'name' => 'Flat Fee Courier',
            'is_active' => true,
        ]);

        // Weight-based market pricing that would incorrectly yield 600 if used.
        CourierMarketPricing::query()->create([
            'courier_id' => $courier->id,
            'market_id' => $this->marketByCode('lk')->id,
            'currency_id' => $this->marketByCode('lk')->currency_id,
            'first_kg_fee' => 600.00,
            'additional_kg_fee' => 100.00,
            'is_active' => true,
        ]);

        CourierService::query()->create([
            'courier_id' => $courier->id,
            'code' => 'STANDARD',
            'name' => 'Standard Delivery',
            'is_active' => true,
            'reseller_fixed_charge' => 450.00,
        ]);

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSee('450.00')
            ->assertDontSee('600.00');

        $payload = $this->validPayload();
        $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertRedirect();

        $order = Order::query()->where('primary_phone_snapshot', $payload['phone'])->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertSame('450.00', (string) $order->courier_fee_amount);
        $this->assertSame('2950.00', (string) $order->customer_payable_amount);
        $this->assertSame((int) $reseller->id, (int) $order->reseller_id);
        $this->assertSame((int) $product->id, (int) $order->items->first()->variant->product_id);
    }

    public function test_price_tampering_fields_are_rejected(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Tamper Product', priceLocked: true);
        $payload = $this->validPayload([
            'unit_selling_price' => 1,
            'selected_selling_price' => 1,
            'product_id' => 999,
            'reseller_id' => 999,
            'source' => 'MANUAL',
        ]);

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertSessionHasErrors([
                'unit_selling_price',
                'selected_selling_price',
                'product_id',
                'reseller_id',
                'source',
            ]);

        $this->assertNull(Order::query()->where('primary_phone_snapshot', $payload['phone'])->first());
    }

    public function test_validation_errors_are_returned_for_missing_fields(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Validation Product', priceLocked: true);

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), [
                'submission_key' => $this->submissionKey(),
            ])
            ->assertSessionHasErrors([
                'first_name',
                'last_name',
                'phone',
                'phone_secondary',
                'delivery_address',
                'quantity',
            ]);
    }

    public function test_phone_must_be_exactly_ten_digits(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Phone Digits Product', priceLocked: true);

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $this->validPayload([
                'phone' => '070123456',
                'phone_secondary' => '07112345678',
            ]))
            ->assertSessionHasErrors(['phone', 'phone_secondary']);
    }

    public function test_delivery_address_rejects_more_than_five_digits(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Address Digits Product', priceLocked: true);

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $this->validPayload([
                'delivery_address' => 'No 12/34, Lane 56, Colombo 07',
            ]))
            ->assertSessionHasErrors('delivery_address');
    }

    public function test_invalid_token_returns_unavailable(): void
    {
        $this->post('/NoSuchTk/orders', $this->validPayload())
            ->assertNotFound();
    }

    public function test_stale_link_rejects_order_when_web_visible_off(): void
    {
        [, $product, $link] = $this->eligibleLinkedProduct('Stale Product', priceLocked: true);
        $product->forceFill(['web_visible' => false])->save();
        $payload = $this->validPayload();

        $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertNotFound()
            ->assertSee('Product unavailable');

        $this->assertNull(Order::query()->where('primary_phone_snapshot', $payload['phone'])->first());
    }

    public function test_unlocked_link_without_saved_price_is_rejected(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Unlocked No Price', priceLocked: false, selectedSellingPrice: null);
        $payload = $this->validPayload();

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertRedirect(route('storefront.product.show', ['token' => $link->token]))
            ->assertSessionHasErrors('product');

        $this->assertNull(Order::query()->where('primary_phone_snapshot', $payload['phone'])->first());
    }

    public function test_unlocked_link_with_saved_price_creates_order_at_that_price(): void
    {
        [, , $link] = $this->eligibleLinkedProduct(
            'Unlocked Priced',
            priceLocked: false,
            selectedSellingPrice: 2750.00,
        );
        $payload = $this->validPayload(['quantity' => 2]);

        $response = $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload);

        $order = Order::query()->where('primary_phone_snapshot', $payload['phone'])->latest('id')->first();
        $this->assertNotNull($order);
        $response->assertRedirect(route('storefront.product.show', ['token' => $link->token]));
        $this->assertSame('5500.00', (string) $order->items_subtotal);
        $this->assertSame('2750.00', (string) $order->items->first()->unit_selling_price);
        $this->assertSame(2, (int) $order->items->first()->quantity);
    }

    public function test_quantity_above_max_is_rejected(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Qty Cap Product', priceLocked: true);
        $payload = $this->validPayload(['quantity' => 3]);

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertSessionHasErrors('quantity');

        $this->assertNull(Order::query()->where('primary_phone_snapshot', $payload['phone'])->first());
    }

    public function test_multi_variant_product_requires_selection_and_uses_selected_variant(): void
    {
        [$reseller, $product, $link] = $this->eligibleLinkedProduct('Variant Product', priceLocked: true);
        $first = $product->variants->first();
        $second = ProductVariant::query()->create([
            'uuid' => (string) Str::uuid(),
            'product_id' => $product->id,
            'name' => 'Large',
            'barcode' => 'BC-'.strtoupper(Str::random(8)),
            'cost' => 1100,
            'selling_price' => 2800,
            'weight' => 0.600,
            'company_commission' => 150,
            'sort_order' => 1,
            'is_active' => true,
            'created_by' => $product->supplier_id,
            'updated_by' => $product->supplier_id,
        ]);

        $payloadMissing = $this->validPayload();
        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $payloadMissing)
            ->assertSessionHasErrors('variant_uuid');

        $payloadWrong = $this->validPayload(['variant_uuid' => (string) Str::uuid()]);
        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $payloadWrong)
            ->assertSessionHasErrors('variant_uuid');

        $payload = $this->validPayload(['variant_uuid' => (string) $second->uuid]);
        $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertRedirect();

        $order = Order::query()->where('primary_phone_snapshot', $payload['phone'])->latest('id')->first();
        $this->assertNotNull($order);
        $this->assertSame((int) $second->id, (int) $order->items->first()->product_variant_id);
        $this->assertNotSame((int) $first->id, (int) $order->items->first()->product_variant_id);
        $this->assertSame('2800.00', (string) $order->items->first()->unit_selling_price);
        $this->assertSame((int) $reseller->id, (int) $order->reseller_id);
    }

    public function test_unapproved_product_rejects_order(): void
    {
        [, $product, $link] = $this->eligibleLinkedProduct('Unapproved Product', priceLocked: true);
        $product->forceFill([
            'approval_status' => 'PENDING_REVIEW',
            'pending_changes' => null,
            'approved_at' => null,
        ])->save();
        $payload = $this->validPayload();

        $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertNotFound()
            ->assertSee('Product unavailable');

        $this->assertNull(Order::query()->where('primary_phone_snapshot', $payload['phone'])->first());
    }

    public function test_duplicate_submission_returns_original_order(): void
    {
        [$reseller, , $link] = $this->eligibleLinkedProduct('Idempotent Product', priceLocked: true);
        $payload = $this->validPayload();

        $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertRedirect();

        $first = Order::query()->where('reseller_id', $reseller->id)->latest('id')->first();
        $this->assertNotNull($first);

        $this->post(route('storefront.orders.store', ['token' => $link->token]), $payload)
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(1, Order::query()->where('reseller_id', $reseller->id)->count());
        $this->assertSame(1, StorefrontCodSubmission::query()
            ->where('submission_key', $payload['submission_key'])
            ->count());
        $this->assertSame($first->id, StorefrontCodSubmission::query()
            ->where('submission_key', $payload['submission_key'])
            ->value('order_id'));
    }

    public function test_conflicting_fingerprint_on_same_submission_key_is_rejected(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Conflict Product', priceLocked: true);
        $key = $this->submissionKey();

        $this->post(route('storefront.orders.store', ['token' => $link->token]), $this->validPayload([
            'submission_key' => $key,
            'phone' => '0701111222',
            'phone_secondary' => '0711111222',
        ]))->assertRedirect();

        $this->from(route('storefront.product.show', ['token' => $link->token]))
            ->post(route('storefront.orders.store', ['token' => $link->token]), $this->validPayload([
                'submission_key' => $key,
                'phone' => '0703333444',
                'phone_secondary' => '0713333444',
            ]))
            ->assertSessionHasErrors('submission_key');

        $this->assertSame(1, Order::query()->where('primary_phone_snapshot', '0701111222')->count());
        $this->assertSame(0, Order::query()->where('primary_phone_snapshot', '0703333444')->count());
    }

    public function test_transactional_failure_does_not_leave_completed_submission_or_order(): void
    {
        [, , $link] = $this->eligibleLinkedProduct('Fail Product', priceLocked: true);

        $mock = Mockery::mock(OrderService::class);
        $mock->shouldReceive('create')
            ->once()
            ->andThrow(new \RuntimeException('forced create failure'));
        $this->app->instance(OrderService::class, $mock);
        $this->app->forgetInstance(\App\Services\Storefront\StorefrontCodOrderService::class);

        $payload = $this->validPayload();

        try {
            $this->withoutExceptionHandling()
                ->post(route('storefront.orders.store', ['token' => $link->token]), $payload);
            $this->fail('Expected create failure to surface.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('forced create failure', $exception->getMessage());
        }

        $this->assertNull(Order::query()->where('primary_phone_snapshot', $payload['phone'])->first());
        $this->assertSame(0, StorefrontCodSubmission::query()
            ->where('submission_key', $payload['submission_key'])
            ->count());
    }

    /**
     * @return array{0: User, 1: Product, 2: \Feeder\Core\Models\StorefrontProductLink}
     */
    private function eligibleLinkedProduct(
        string $productName,
        bool $priceLocked,
        ?float $selectedSellingPrice = null,
    ): array {
        $reseller = $this->makeResellerUser();
        $supplier = $this->makeSupplierUser();
        $this->assignSupplier($reseller, $supplier);
        $product = $this->makeProduct($supplier, $productName, $priceLocked);

        if ($priceLocked) {
            $link = $this->links->ensureLink($reseller, $product);
        } elseif ($selectedSellingPrice !== null) {
            $link = $this->links->ensureLink($reseller, $product, $selectedSellingPrice);
        } else {
            $link = \Feeder\Core\Models\StorefrontProductLink::query()->create([
                'uuid' => UuidService::generate(),
                'reseller_id' => $reseller->id,
                'product_id' => $product->id,
                'token' => $this->links->generateUniqueToken(),
                'selected_selling_price' => null,
            ]);
        }

        return [$reseller, $product, $link];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'submission_key' => $this->submissionKey(),
            'first_name' => 'Kasun',
            'last_name' => 'Perera',
            'phone' => '070'.random_int(1000000, 9999999),
            'phone_secondary' => '071'.random_int(1000000, 9999999),
            'delivery_address' => '12 Example Road, Colombo',
            'quantity' => 1,
        ], $overrides);
    }

    private function submissionKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function makePortal(PortalCode $code): Portal
    {
        return Portal::query()->firstOrCreate(
            ['code' => $code->value],
            [
                'uuid' => UuidService::generate(),
                'name' => $code->value.' Portal',
                'subdomain' => Str::lower($code->value).'-'.Str::lower(Str::random(4)),
                'description' => $code->value.' Portal',
                'is_active' => true,
            ]
        );
    }

    private function makeResellerUser(): User
    {
        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $this->makePortal(PortalCode::RESELLER)->id,
            'name' => 'Reseller Co '.Str::upper(Str::random(4)),
            'email' => 'reseller-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
            'home_country_id' => $this->countryByIso('LK')->id,
        ]);

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $company->phone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();
        $this->configureResellerCompany($company, ['lk']);

        return $user->fresh(['company.owner']);
    }

    private function makeSupplierUser(): User
    {
        $company = Company::query()->create([
            'uuid' => UuidService::generate(),
            'portal_id' => $this->makePortal(PortalCode::SUPPLIER)->id,
            'name' => 'Supplier Co '.Str::upper(Str::random(4)),
            'email' => 'supplier-'.Str::lower(Str::random(6)).'@feeder.local',
            'phone' => '077'.random_int(1000000, 9999999),
            'status' => CompanyStatus::ACTIVE->value,
            'operation_market_id' => $this->marketByCode('lk')->id,
        ]);

        $user = User::query()->create([
            'uuid' => UuidService::generate(),
            'company_id' => $company->id,
            'email' => $company->email,
            'phone' => $company->phone,
            'password' => Hash::make('password'),
            'user_type' => UserType::OWNER->value,
            'status' => UserStatus::ACTIVE->value,
            'phone_verified_at' => now(),
        ]);

        $company->forceFill(['owner_user_id' => $user->id])->save();
        $this->configureSupplierCompany($company, 'lk');

        return $user->fresh(['company']);
    }

    private function assignSupplier(User $reseller, User $supplier): void
    {
        ResellerSupplierAssignment::query()->create([
            'uuid' => (string) Str::uuid(),
            'reseller_id' => $reseller->id,
            'supplier_id' => $supplier->id,
            'assigned_by' => $reseller->id,
        ]);
    }

    private function makeProduct(User $supplier, string $productName, bool $priceLocked): Product
    {
        $category = ProductCategory::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'General',
            'slug' => 'general-'.Str::lower(Str::random(6)),
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'uuid' => (string) Str::uuid(),
            'supplier_id' => $supplier->id,
            'category_id' => $category->id,
            'market_id' => $this->marketByCode('lk')->id,
            'name' => $productName,
            'slug' => Str::slug($productName).'-'.Str::lower(Str::random(6)),
            'status' => ProductStatus::ACTIVE,
            'system_visible' => true,
            'web_visible' => true,
            'price_locked' => $priceLocked,
            'published_at' => now(),
            'created_by' => $supplier->id,
            'updated_by' => $supplier->id,
        ]);

        ProductDescription::query()->create([
            'product_id' => $product->id,
            'language_code' => 'en',
            'description' => $productName.' description',
        ]);

        ProductVariant::query()->create([
            'uuid' => (string) Str::uuid(),
            'product_id' => $product->id,
            'name' => 'Default',
            'barcode' => 'BC-'.strtoupper(Str::random(8)),
            'cost' => 1000,
            'selling_price' => 2500,
            'suggested_price_min' => $priceLocked ? null : 2000,
            'suggested_price_max' => $priceLocked ? null : 3000,
            'weight' => 0.500,
            'company_commission' => 150,
            'sort_order' => 0,
            'is_active' => true,
            'created_by' => $supplier->id,
            'updated_by' => $supplier->id,
        ]);

        return $product->fresh(['variants', 'descriptions', 'market.currency', 'category']);
    }

    private function ensureStorefrontSchema(): void
    {
        if (! Schema::hasTable('storefront_product_links')) {
            $migration = require base_path('../dropshipping-db/database/migrations/2026_11_17_160000_create_storefront_product_links_table.php');
            $migration->up();
        }

        if (! Schema::hasColumn('storefront_product_links', 'selected_selling_price')) {
            $migration = require base_path('../dropshipping-db/database/migrations/2026_11_18_120000_add_selected_selling_price_to_storefront_product_links_table.php');
            $migration->up();
        }
    }

    private function ensureCodSubmissionSchema(): void
    {
        if (Schema::hasTable('storefront_cod_submissions')) {
            return;
        }

        $migration = require base_path('../dropshipping-db/database/migrations/2026_11_17_170000_create_storefront_cod_submissions_table.php');
        $migration->up();
    }
}
