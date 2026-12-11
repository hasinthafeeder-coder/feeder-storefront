<?php

namespace Tests\Feature\Storefront;

use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\FileCategory;
use Feeder\Core\Enums\PortalCode;
use Feeder\Core\Enums\ProductApprovalStatus;
use Feeder\Core\Enums\ProductStatus;
use Feeder\Core\Enums\UserStatus;
use Feeder\Core\Enums\UserType;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\File;
use Feeder\Core\Models\Portal;
use Feeder\Core\Models\Product;
use Feeder\Core\Models\ProductCategory;
use Feeder\Core\Models\ProductDescription;
use Feeder\Core\Models\ProductImage;
use Feeder\Core\Models\ProductVariant;
use Feeder\Core\Models\ResellerSupplierAssignment;
use Feeder\Core\Models\StorefrontProductLink;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Storefront\StorefrontProductLinkService;
use Feeder\Core\Services\UuidService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\SetsUpMarketData;
use Tests\Support\UsesMysqlTestDatabase;
use Tests\TestCase;

class StorefrontProductResolveTest extends TestCase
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

        $this->links = app(StorefrontProductLinkService::class);
    }

    protected function tearDown(): void
    {
        $this->tearDownMysqlTestDatabase();

        parent::tearDown();
    }

    public function test_valid_token_renders_product_page(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Storefront Visible Product');
        $link = $this->links->ensureLink($reseller, $product);

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSee('Storefront Visible Product')
            ->assertSee('Continue')
            ->assertSee('Courier charge')
            ->assertSee('Total order value')
            ->assertSee($reseller->company->name)
            ->assertSee('English', false)
            ->assertSee('Storefront Visible Product description')
            ->assertDontSee('සිංහල', false)
            ->assertDontSee('தமிழ்', false);
    }

    public function test_multi_variant_selector_appears_only_in_checkout_step_one(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Dual Variant Product');
        ProductVariant::query()->create([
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

        $link = $this->links->ensureLink($reseller, $product);
        $html = $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSee('Continue')
            ->assertSee('Order review')
            ->assertSee('id="review-variant-label"', false)
            ->assertSee('variant-form-', false)
            ->getContent();

        $this->assertSame(0, substr_count($html, 'variant-display-'));
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'variant-form-'));
        $this->assertSame(2, substr_count($html, 'name="variant_uuid_form"'));
        $this->assertStringContainsString('data-cod-step="details"', $html);
        $this->assertStringContainsString('data-cod-step="review"', $html);
        $this->assertStringNotContainsString('storefront-variant-input" type="radio" name="variant_uuid_display"', $html);
    }

    public function test_product_page_shows_available_language_descriptions_only(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Multilingual Product');
        ProductDescription::query()->create([
            'product_id' => $product->id,
            'language_code' => 'si',
            'description' => 'සිංහල විස්තරය',
        ]);
        ProductDescription::query()->create([
            'product_id' => $product->id,
            'language_code' => 'ta',
            'description' => 'தமிழ் விவரம்',
        ]);
        // Empty Tamil-equivalent blank should never appear; empty English is omitted separately below.
        ProductDescription::query()->create([
            'product_id' => $product->id,
            'language_code' => 'xx',
            'description' => 'Unsupported language must be ignored',
        ]);

        $link = $this->links->ensureLink($reseller, $product);

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSeeInOrder([
                'සිංහල',
                'සිංහල විස්තරය',
                'English',
                'Multilingual Product description',
                'தமிழ்',
                'தமிழ் விவரம்',
            ], false)
            ->assertDontSee('Unsupported language must be ignored');
    }

    public function test_product_page_omits_empty_language_description_sections(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Partial Language Product');
        ProductDescription::query()->where('product_id', $product->id)->delete();
        ProductDescription::query()->create([
            'product_id' => $product->id,
            'language_code' => 'ta',
            'description' => 'தமிழ் மட்டும்',
        ]);
        ProductDescription::query()->create([
            'product_id' => $product->id,
            'language_code' => 'si',
            'description' => '   ',
        ]);

        $link = $this->links->ensureLink($reseller, $product);

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSeeInOrder(['தமிழ்', 'தமிழ் மட்டும்'], false)
            ->assertDontSee('English', false)
            ->assertDontSee('සිංහල', false);
    }

    public function test_invalid_token_returns_unavailable_page(): void
    {
        $this->get('/NoSuchTk')
            ->assertNotFound()
            ->assertSee('Product unavailable');
    }

    public function test_web_visible_off_returns_unavailable_for_existing_link(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Web Off Product');
        $link = $this->links->ensureLink($reseller, $product);

        $product->forceFill(['web_visible' => false])->save();

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertNotFound()
            ->assertSee('Product unavailable');

        $this->assertDatabaseHas('storefront_product_links', [
            'id' => $link->id,
            'token' => $link->token,
        ]);
    }

    public function test_inactive_product_returns_unavailable_and_restores_later(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Inactive Link Product');
        $link = $this->links->ensureLink($reseller, $product);

        $product->forceFill(['status' => ProductStatus::INACTIVE])->save();

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertNotFound();

        $product->forceFill(['status' => ProductStatus::ACTIVE])->save();

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSee('Inactive Link Product');
    }

    public function test_unapproved_product_returns_unavailable(): void
    {
        [$reseller, $product] = $this->eligibleResellerAndProduct('Unapproved Link Product');
        $link = $this->links->ensureLink($reseller, $product);

        $product->forceFill([
            'approval_status' => ProductApprovalStatus::PENDING_REVIEW,
            'pending_changes' => null,
            'approved_at' => null,
        ])->save();

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertNotFound();
    }

    public function test_home_does_not_expose_product_catalog(): void
    {
        $this->get('/')
            ->assertNotFound()
            ->assertSee('Use a product link');
    }

    public function test_product_page_uses_token_scoped_image_route_and_proxy_rejects_foreign_files(): void
    {
        config([
            'feeder.file_server.url' => 'http://files.test',
            'feeder.file_server.api_key' => 'test-key',
        ]);

        [$reseller, $product] = $this->eligibleResellerAndProduct('Image Product');
        $file = File::query()->create([
            'uuid' => UuidService::generate(),
            'application' => 'SUPPLIER',
            'entity_type' => 'PRODUCT',
            'entity_uuid' => UuidService::generate(),
            'category' => FileCategory::PRODUCT_IMAGE->value,
            'disk' => 'feeder',
            'path' => 'products/'.Str::lower(Str::random(12)).'.jpg',
            'original_name' => 'product.jpg',
            'extension' => 'jpg',
            'mime_type' => 'image/jpeg',
            'size' => 2048,
            'checksum' => hash('sha256', Str::random(16)),
            'visibility' => 'PRIVATE',
            'status' => 'ACTIVE',
        ]);
        ProductImage::query()->create([
            'product_id' => $product->id,
            'file_id' => $file->id,
            'is_primary' => true,
            'sort_order' => 0,
        ]);
        $link = $this->links->ensureLink($reseller, $product);

        $expectedUrl = route('storefront.product.file', [
            'token' => $link->token,
            'uuid' => $file->uuid,
        ]);

        $this->get(route('storefront.product.show', ['token' => $link->token]))
            ->assertOk()
            ->assertSee($expectedUrl, false);

        Http::fake([
            'files.test/*' => Http::response('img-bytes', 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $this->get($expectedUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->get(route('storefront.product.file', [
            'token' => $link->token,
            'uuid' => (string) Str::uuid(),
        ]))->assertNotFound();
    }

    /**
     * @return array{0: User, 1: Product}
     */
    private function eligibleResellerAndProduct(string $productName): array
    {
        $reseller = $this->makeResellerUser();
        $supplier = $this->makeSupplierUser();
        $this->assignSupplier($reseller, $supplier);
        $product = $this->makeProduct($supplier, $productName);

        return [$reseller, $product];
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

        return $user->fresh(['company']);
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

    private function makeProduct(User $supplier, string $productName): Product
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
            'price_locked' => true,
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
}
