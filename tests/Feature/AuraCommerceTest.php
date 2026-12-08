<?php

namespace Tests\Feature;

use App\Enums\ContentSource;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ProductStatus;
use App\Enums\ProductVisibility;
use App\Enums\UserRole;
use App\Models\DeliveryRegion;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Notifications\ConfirmEmailNotification;
use App\Notifications\NewUserRegisteredNotification;
use App\Notifications\OrderCancelledByCustomerNotification;
use App\Notifications\OrderPaymentStatusChangedNotification;
use App\Notifications\OrderStatusChangedNotification;
use App\Services\BarcodeService;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\ReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class AuraCommerceTest extends TestCase
{
    use RefreshDatabase;

    protected function createProduct(array $overrides = []): Product
    {
        return Product::query()->create(array_merge([
            'name' => 'Test Serum',
            'slug' => 'test-serum-'.uniqid(),
            'sku' => 'SKU-'.uniqid(),
            'barcode' => 'BC'.uniqid(),
            'price' => 100,
            'cost_price' => 40,
            'stock_quantity' => 10,
            'reserved_quantity' => 0,
            'low_stock_threshold' => 2,
            'track_inventory' => true,
            'has_variants' => false,
            'status' => ProductStatus::Active,
            'visibility' => ProductVisibility::Public,
            'stock_status' => 'in_stock',
            'content_source' => ContentSource::Verified,
            'content_approved_at' => now(),
            'published_at' => now(),
        ], $overrides));
    }

    protected function createRegion(string $code = 'BEI'): DeliveryRegion
    {
        return DeliveryRegion::query()->create([
            'name' => 'Beirut Central',
            'code' => $code,
            'fee' => 3,
            'description' => 'Hamra, Achrafieh, Verdun, Mar Mikhael, Mazraa, Rawche, Jnah, Downtown, Ras Beirut, Gemmayze, Badaro, Dahye.',
            'is_active' => true,
        ]);
    }

    public function test_guest_can_view_home_and_shop(): void
    {
        $this->createProduct(['name' => 'Shop Serum', 'slug' => 'shop-serum', 'sku' => 'SKU-SHOP', 'barcode' => 'BC-SHOP']);

        $this->get('/')
            ->assertOk()
            ->assertSeeInOrder([__('storefront.featured'), __('storefront.new_arrivals')]);

        $this->createProduct([
            'name' => 'Home Rail One',
            'slug' => 'home-rail-one',
            'sku' => 'SKU-RAIL-1',
            'barcode' => 'BC-RAIL-1',
            'is_featured' => true,
            'is_new' => true,
        ]);
        $this->createProduct([
            'name' => 'Home Rail Two',
            'slug' => 'home-rail-two',
            'sku' => 'SKU-RAIL-2',
            'barcode' => 'BC-RAIL-2',
            'is_featured' => true,
            'is_new' => true,
        ]);
        $this->createProduct([
            'name' => 'Home Rail Three',
            'slug' => 'home-rail-three',
            'sku' => 'SKU-RAIL-3',
            'barcode' => 'BC-RAIL-3',
            'is_featured' => true,
            'is_new' => true,
        ]);
        \Illuminate\Support\Facades\Cache::forget('storefront.home');

        $home = $this->get('/')
            ->assertOk()
            ->assertSee('grid-cols-2 items-stretch gap-5 md:grid-cols-4', false)
            ->assertSee(__('storefront.show_more'))
            ->assertSee(route('shop', ['featured' => 1]), false)
            ->assertSee(route('shop', ['new' => 1]), false)
            ->assertSee(route('shop', ['gender' => 'women']), false)
            ->assertSee(route('shop', ['gender' => 'men']), false)
            ->assertSee(route('shop', ['gender' => 'unisex']), false)
            ->assertSee(route('shop', ['bestseller' => 1]), false)
            ->assertDontSee('id="home-show-more"', false)
            ->assertDontSee('data-rail-next', false)
            ->assertDontSee('data-product-rail', false);
        $this->assertSame(
            6,
            substr_count($home->getContent(), __('storefront.show_more'))
        );
        $this->get(route('shop', ['new' => 1]))
            ->assertOk()
            ->assertSee('Home Rail One')
            ->assertDontSee('Shop Serum');
        $this->get(route('shop', ['featured' => 1]))
            ->assertOk()
            ->assertSee('Home Rail One')
            ->assertDontSee('Shop Serum');
        $this->get('/shop')
            ->assertOk()
            ->assertSee('Shop Serum')
            ->assertSee('Add to bag')
            ->assertSee('Quantity', false)
            ->assertSee('Add to wishlist', false);
    }

    public function test_guest_can_add_product_to_bag_from_listing(): void
    {
        $product = $this->createProduct(['name' => 'Direct Bag Serum', 'slug' => 'direct-bag-serum']);

        $this->postJson(route('cart.store'), [
            'product_id' => $product->id,
            'quantity' => 3,
        ])->assertOk()->assertJson(['ok' => true]);

        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee('Direct Bag Serum');

        $cart = app(\App\Services\CartService::class)->getOrCreateCart();
        $this->assertEquals(3, (int) $cart->items()->where('product_id', $product->id)->value('quantity'));
    }

    public function test_cart_store_picks_default_in_stock_variant(): void
    {
        $product = $this->createProduct([
            'has_variants' => true,
            'stock_quantity' => 0,
        ]);

        $product->variants()->create([
            'name' => 'Empty shade',
            'sku' => 'VAR-EMPTY-'.uniqid(),
            'stock_quantity' => 0,
            'reserved_quantity' => 0,
            'is_active' => true,
            'is_default' => true,
            'price' => 20,
        ]);

        $ready = $product->variants()->create([
            'name' => 'Ready shade',
            'sku' => 'VAR-READY-'.uniqid(),
            'stock_quantity' => 4,
            'reserved_quantity' => 0,
            'is_active' => true,
            'is_default' => false,
            'price' => 20,
        ]);

        $this->postJson(route('cart.store'), [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertDatabaseHas('cart_items', [
            'product_id' => $product->id,
            'product_variant_id' => $ready->id,
            'quantity' => 1,
        ]);
    }

    public function test_customer_can_save_product_to_wishlist_from_listing(): void
    {
        $user = User::factory()->customer()->create();
        $product = $this->createProduct(['name' => 'Wishlist Serum']);

        $this->actingAs($user)
            ->postJson(route('wishlist.toggle'), [
                'product_id' => $product->id,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('wished', true);

        $this->get(route('wishlist.index'))
            ->assertOk()
            ->assertSee('Wishlist Serum')
            ->assertSee('Remove from wishlist', false);

        $this->actingAs($user)
            ->postJson(route('wishlist.toggle'), [
                'product_id' => $product->id,
            ])
            ->assertOk()
            ->assertJsonPath('wished', false);

        $this->assertDatabaseMissing('wishlist_items', [
            'product_id' => $product->id,
        ]);

        $this->get(route('wishlist.index'))
            ->assertOk()
            ->assertDontSee('Wishlist Serum');
    }

    public function test_shop_product_card_can_cycle_variants(): void
    {
        $product = $this->createProduct([
            'name' => 'Shade Palette',
            'slug' => 'shade-palette',
            'has_variants' => true,
            'stock_quantity' => 0,
        ]);

        $product->variants()->create([
            'name' => 'Soft Ivory',
            'sku' => 'VAR-IVORY-'.uniqid(),
            'stock_quantity' => 3,
            'reserved_quantity' => 0,
            'is_active' => true,
            'is_default' => true,
            'price' => 22,
        ]);

        $product->variants()->create([
            'name' => 'Warm Sand',
            'sku' => 'VAR-SAND-'.uniqid(),
            'stock_quantity' => 2,
            'reserved_quantity' => 0,
            'is_active' => true,
            'price' => 24,
        ]);

        $this->get('/shop')
            ->assertOk()
            ->assertSee('Shade Palette')
            ->assertSee('Previous option', false)
            ->assertSee('Next option', false)
            ->assertSee('Soft Ivory', false)
            ->assertSee('Warm Sand', false);
    }

    public function test_customer_can_register_and_login(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create(['is_active' => true]);

        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'testuser@example.com',
            'password' => 'Str0ngPassphrase1',
            'password_confirmation' => 'Str0ngPassphrase1',
        ])->assertRedirect('/');

        $this->assertAuthenticated();
        Notification::assertSentTo($admin, NewUserRegisteredNotification::class);

        $registered = User::query()->where('email', 'testuser@example.com')->sole();
        $this->assertSame(UserRole::Customer, $registered->role);
        $this->assertFalse($registered->emailIsConfirmed());
        Notification::assertSentTo($registered, ConfirmEmailNotification::class);

        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();

        $this->post('/login', [
            'email' => 'testuser@example.com',
            'password' => 'Str0ngPassphrase1',
        ])->assertRedirect('/');
        $this->assertAuthenticated();
    }

    public function test_admin_routes_are_protected(): void
    {
        $this->get('/admin')->assertRedirect('/login');

        $customer = User::factory()->customer()->create();
        $this->actingAs($customer)->get('/admin')->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_product_crud_admin_and_unique_barcode_and_sku(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        $this->post('/admin/products', [
            'name' => 'Cream',
            'sku' => 'AO-TEST-1',
            'barcode' => '6229990000001',
            'price' => 200,
            'stock_quantity' => 5,
            'status' => 'active',
            'visibility' => 'public',
            'track_inventory' => 1,
        ])->assertRedirect();

        $this->assertDatabaseHas('products', ['sku' => 'AO-TEST-1', 'barcode' => '6229990000001']);

        $this->post('/admin/products', [
            'name' => 'Cream 2',
            'sku' => 'AO-TEST-2',
            'barcode' => '6229990000001',
            'price' => 200,
            'stock_quantity' => 5,
            'status' => 'active',
            'visibility' => 'public',
        ])->assertSessionHasErrors('barcode');

        $this->post('/admin/products', [
            'name' => 'Cream 3',
            'sku' => 'AO-TEST-1',
            'barcode' => '6229990000009',
            'price' => 200,
            'stock_quantity' => 5,
            'status' => 'active',
            'visibility' => 'public',
        ])->assertSessionHasErrors('sku');
    }

    public function test_admin_can_view_restore_and_permanently_delete_products(): void
    {
        $admin = User::factory()->admin()->create();
        $product = $this->createProduct([
            'name' => 'Retired Serum',
            'slug' => 'retired-serum',
            'sku' => 'SKU-TRASH',
            'barcode' => 'BC-TRASH',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.products.destroy', $product))
            ->assertRedirect(route('admin.products.index'));

        $this->assertSoftDeleted('products', ['id' => $product->id]);

        $this->actingAs($admin)
            ->get(route('admin.products.index'))
            ->assertOk()
            ->assertDontSee('Retired Serum');

        $this->actingAs($admin)
            ->get(route('admin.products.trashed'))
            ->assertOk()
            ->assertSee('Retired Serum')
            ->assertSee('Deleted products');

        $this->actingAs($admin)
            ->post(route('admin.products.restore', $product))
            ->assertRedirect(route('admin.products.index'));

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'deleted_at' => null,
            'name' => 'Retired Serum',
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.products.destroy', $product))
            ->assertRedirect(route('admin.products.index'));

        $this->actingAs($admin)
            ->delete(route('admin.products.force-destroy', $product))
            ->assertRedirect(route('admin.products.trashed'));

        $this->assertDatabaseMissing('products', ['id' => $product->id]);

        $this->actingAs($admin)
            ->get(route('admin.products.trashed'))
            ->assertOk()
            ->assertDontSee('Retired Serum');
    }

    public function test_admin_can_bulk_restore_and_permanently_delete_products(): void
    {
        $admin = User::factory()->admin()->create();
        $restore = $this->createProduct(['name' => 'Restore Me', 'sku' => 'SKU-BULK-R', 'barcode' => 'BC-BULK-R']);
        $remove = $this->createProduct(['name' => 'Remove Me', 'sku' => 'SKU-BULK-F', 'barcode' => 'BC-BULK-F']);

        $restore->delete();
        $remove->delete();

        $this->actingAs($admin)
            ->post(route('admin.products.bulk-restore'), ['ids' => [$restore->id]])
            ->assertRedirect(route('admin.products.index'));

        $this->assertDatabaseHas('products', ['id' => $restore->id, 'deleted_at' => null]);

        $this->actingAs($admin)
            ->delete(route('admin.products.bulk-force-destroy'), ['ids' => [$remove->id]])
            ->assertRedirect(route('admin.products.trashed'));

        $this->assertDatabaseMissing('products', ['id' => $remove->id]);
    }

    public function test_admin_can_view_and_activate_inactive_products(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = $this->createProduct([
            'name' => 'Draft Mist',
            'sku' => 'SKU-DRAFT',
            'barcode' => 'BC-DRAFT',
            'slug' => 'draft-mist',
            'status' => ProductStatus::Draft,
        ]);
        $archived = $this->createProduct([
            'name' => 'Archived Oil',
            'sku' => 'SKU-ARCH',
            'barcode' => 'BC-ARCH',
            'slug' => 'archived-oil',
            'status' => ProductStatus::Archived,
        ]);
        $live = $this->createProduct([
            'name' => 'Live Serum',
            'sku' => 'SKU-LIVE',
            'barcode' => 'BC-LIVE',
            'slug' => 'live-serum',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.products.index'))
            ->assertOk()
            ->assertSee('Live Serum')
            ->assertDontSee('Draft Mist')
            ->assertDontSee('Archived Oil');

        $this->actingAs($admin)
            ->get(route('admin.products.inactive'))
            ->assertOk()
            ->assertSee('Draft Mist')
            ->assertSee('Archived Oil')
            ->assertDontSee('Live Serum');

        foreach ([$draft, $archived] as $product) {
            ProductImage::query()->create([
                'product_id' => $product->id,
                'path' => 'products/'.$product->sku.'.jpg',
                'alt' => $product->name,
                'sort_order' => 0,
                'is_primary' => true,
            ]);
        }

        $this->actingAs($admin)
            ->post(route('admin.products.activate', $draft))
            ->assertRedirect(route('admin.products.inactive'));

        $this->assertEquals(ProductStatus::Active, $draft->fresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.products.bulk-activate'), ['ids' => [$archived->id]])
            ->assertRedirect(route('admin.products.inactive'));

        $this->assertEquals(ProductStatus::Active, $archived->fresh()->status);
    }

    public function test_admin_can_activate_all_inactive_products_without_selecting(): void
    {
        $admin = User::factory()->admin()->create();
        $ready = $this->createProduct([
            'name' => 'Ready Draft',
            'sku' => 'SKU-ALL-READY',
            'barcode' => 'BC-ALL-READY',
            'slug' => 'ready-draft',
            'status' => ProductStatus::Draft,
            'published_at' => null,
        ]);
        $incomplete = $this->createProduct([
            'name' => 'Incomplete Draft',
            'sku' => 'SKU-ALL-INCOMPLETE',
            'barcode' => null,
            'slug' => 'incomplete-draft',
            'status' => ProductStatus::Draft,
            'price' => null,
            'cost_price' => null,
            'stock_quantity' => null,
            'published_at' => null,
        ]);
        ProductImage::query()->create([
            'product_id' => $ready->id,
            'path' => 'products/'.$ready->sku.'.jpg',
            'alt' => $ready->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.products.inactive'))
            ->post(route('admin.products.bulk-activate'), ['scope' => 'all'])
            ->assertRedirect(route('admin.products.inactive'))
            ->assertSessionHas('success');

        $this->assertSame(ProductStatus::Active, $ready->fresh()->status);
        $this->assertNotNull($ready->fresh()->content_approved_at);
        $this->assertSame(ProductStatus::Draft, $incomplete->fresh()->status);
    }

    public function test_saving_a_product_returns_to_the_same_list_page_it_was_opened_from(): void
    {
        $admin = User::factory()->admin()->create();
        $product = $this->createProduct([
            'name' => 'Page Two Product',
            'sku' => 'SKU-PAGE2',
            'barcode' => 'BC-PAGE2',
            'slug' => 'page-two-product',
        ]);
        ProductImage::query()->create([
            'product_id' => $product->id,
            'path' => 'products/'.$product->sku.'.jpg',
            'alt' => $product->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);
        $imageId = $product->images()->value('id');
        $listUrl = '/admin/products?page=2&q=serum';

        $this->actingAs($admin)
            ->get($listUrl)
            ->assertOk();

        $this->get(route('admin.products.edit', ['product' => $product, 'return_to' => $listUrl]))
            ->assertOk()
            ->assertSee('name="return_to"', false)
            ->assertSee(e($listUrl), false);

        $payload = [
            'name' => 'Page Two Product Renamed',
            'slug' => $product->slug,
            'barcode' => $product->barcode,
            'price' => 18,
            'cost_price' => 8,
            'stock_quantity' => 12,
            'status' => ProductStatus::Active->value,
            'visibility' => ProductVisibility::Public->value,
            'existing_image_ids' => [$imageId],
        ];

        $this->put(route('admin.products.update', $product), $payload + ['return_to' => $listUrl])
            ->assertRedirect($listUrl)
            ->assertSessionHas('success', 'Product updated.');

        // Anything that is not a product list page is ignored (no open redirect).
        foreach (['https://evil.example/admin/products', '//evil.example', '/admin/orders', '/admin/products/1/edit'] as $bad) {
            $this->put(route('admin.products.update', $product), $payload + ['return_to' => $bad])
                ->assertRedirect(route('admin.products.index'));
        }
    }

    public function test_saving_an_inactive_product_returns_to_the_inactive_list(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = $this->createProduct([
            'name' => 'Draft Gift Set',
            'sku' => 'SKU-EDIT-DRAFT',
            'barcode' => 'BC-EDIT-DRAFT',
            'slug' => 'draft-gift-set',
            'status' => ProductStatus::Draft,
            'published_at' => null,
        ]);
        ProductImage::query()->create([
            'product_id' => $draft->id,
            'path' => 'products/'.$draft->sku.'.jpg',
            'alt' => $draft->name,
            'sort_order' => 0,
            'is_primary' => true,
        ]);

        $imageId = $draft->images()->value('id');
        $payload = [
            'name' => 'Draft Gift Set Ready',
            'slug' => $draft->slug,
            'barcode' => $draft->barcode,
            'price' => 18,
            'cost_price' => 8,
            'stock_quantity' => 12,
            'status' => ProductStatus::Draft->value,
            'visibility' => ProductVisibility::Public->value,
            'existing_image_ids' => [$imageId],
        ];

        $this->actingAs($admin)
            ->put(route('admin.products.update', $draft), $payload)
            ->assertRedirect(route('admin.products.inactive'))
            ->assertSessionHas('success', 'Product updated.');

        $this->assertSame('Draft Gift Set Ready', $draft->fresh()->name);
        $this->assertSame(ProductStatus::Draft, $draft->fresh()->status);

        $this->actingAs($admin)
            ->put(route('admin.products.update', $draft), array_merge($payload, [
                'name' => 'Draft Gift Set Live',
                'status' => ProductStatus::Active->value,
            ]))
            ->assertRedirect(route('admin.products.inactive'))
            ->assertSessionHas('success', 'Product updated.');

        $this->assertSame(ProductStatus::Active, $draft->fresh()->status);

        $this->createProduct([
            'name' => 'Still Draft',
            'sku' => 'SKU-STILL-DRAFT',
            'barcode' => 'BC-STILL-DRAFT',
            'slug' => 'still-draft',
            'status' => ProductStatus::Draft,
            'published_at' => null,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.products.inactive'))
            ->assertOk()
            ->assertSee('Still Draft')
            ->assertSee('Activate all')
            ->assertDontSee('Draft Gift Set Live');
    }

    public function test_admin_can_create_hot_offer_as_a_bundle_customers_must_buy_together(): void
    {
        $admin = User::factory()->admin()->create();
        $cream = $this->createProduct([
            'name' => 'Offer Cream',
            'price' => 100,
            'sku' => 'SKU-OFFER',
            'barcode' => 'BC-OFFER',
            'slug' => 'offer-cream',
        ]);
        $mist = $this->createProduct([
            'name' => 'Offer Mist',
            'price' => 60,
            'sku' => 'SKU-OFFER-2',
            'barcode' => 'BC-OFFER-2',
            'slug' => 'offer-mist',
        ]);

        Storage::fake('public');
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==');

        $this->actingAs($admin)
            ->post(route('admin.offers.store'), [
                'title' => 'Weekend Deal',
                'is_active' => 1,
                'total_price' => 115,
                'image' => UploadedFile::fake()->createWithContent('weekend-deal.jpg', $jpeg),
                'products' => [
                    ['id' => $cream->id, 'quantity' => 1],
                    ['id' => $mist->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect(route('admin.offers.index'));

        $this->assertDatabaseHas('offers', ['title' => 'Weekend Deal']);
        $this->assertEquals(100.0, $cream->fresh()->effectivePrice());
        $this->assertNull($cream->fresh()->compareAtPrice());

        $this->post('/logout');

        $this->get(route('offers.index'))
            ->assertOk()
            ->assertSee('Weekend Deal')
            ->assertSee('2 pieces');

        $offer = \App\Models\Offer::query()->where('title', 'Weekend Deal')->firstOrFail();
        $this->assertNotEmpty($offer->image_path);
        Storage::disk('public')->assertExists($offer->image_path);

        $this->get(route('offers.show', $offer->slug))
            ->assertOk()
            ->assertSee($offer->imageUrl(), false)
            ->assertSee('Offer Cream')
            ->assertSee('Offer Mist')
            ->assertSee('115.00')
            ->assertDontSee('75.00')
            ->assertSee('Add to bag');

        $this->get('/')
            ->assertOk()
            ->assertSee('Hot offers')
            ->assertSee('Weekend Deal');

        $this->get(route('products.show', $cream->slug))
            ->assertOk()
            ->assertSee('Sold as a set')
            ->assertSee('Weekend Deal');

        $this->post(route('cart.store'), [
            'product_id' => $cream->id,
            'quantity' => 1,
        ])->assertRedirect();

        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee('100.00')
            ->assertDontSee('75.00');

        $this->post(route('offers.cart', $offer->slug))
            ->assertRedirect(route('cart.index'));

        $this->get(route('cart.index'))
            ->assertOk()
            ->assertSee('Weekend Deal')
            ->assertSee('Offer Cream')
            ->assertSee('Offer Mist')
            ->assertSee('115.00')
            ->assertDontSee('75.00')
            ->assertSee('Remove offer');

        $cart = app(\App\Services\CartService::class)->getOrCreateCart();
        $this->assertEquals(215.0, round(app(\App\Services\CartService::class)->subtotal($cart), 2));

        $offerItem = $cart->items()->where('offer_id', $offer->id)->firstOrFail();
        $this->delete(route('cart.destroy', $offerItem))->assertRedirect();

        $cart->refresh();
        $this->assertEquals(0, $cart->items()->where('offer_id', $offer->id)->count());
    }

    public function test_admin_can_create_a_single_product_offer_with_an_amount(): void
    {
        $admin = User::factory()->admin()->create();
        $cream = $this->createProduct([
            'name' => 'Trio Cream',
            'price' => 20,
            'sku' => 'SKU-TRIO',
            'barcode' => 'BC-TRIO',
            'slug' => 'trio-cream',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.offers.store'), [
                'title' => 'Three for less',
                'is_active' => 1,
                'total_price' => 12,
                'products' => [
                    ['id' => $cream->id, 'quantity' => 3],
                ],
            ])
            ->assertRedirect(route('admin.offers.index'));

        $this->assertDatabaseHas('offer_products', [
            'product_id' => $cream->id,
            'offer_price' => 12.00,
            'quantity' => 3,
        ]);

        $this->post('/logout');

        $offer = \App\Models\Offer::query()->where('title', 'Three for less')->firstOrFail();

        $this->get(route('offers.show', $offer->slug))
            ->assertOk()
            ->assertSee('Trio Cream')
            ->assertSee('3 × included')
            ->assertSee('12.00')
            ->assertDontSee('36.00');

        $this->post(route('offers.cart', $offer->slug))
            ->assertRedirect(route('cart.index'));

        $cart = app(\App\Services\CartService::class)->getOrCreateCart();
        $this->assertEquals(3, (int) $cart->items()->where('offer_id', $offer->id)->value('quantity'));
        $this->assertEquals(12.0, round(app(\App\Services\CartService::class)->subtotal($cart), 2));
    }

    public function test_offer_total_cannot_exceed_the_regular_item_total(): void
    {
        $admin = User::factory()->admin()->create();
        $cream = $this->createProduct([
            'name' => 'Cap Cream',
            'price' => 5,
            'sku' => 'SKU-CAP',
            'barcode' => 'BC-CAP',
            'slug' => 'cap-cream',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.offers.create'))
            ->post(route('admin.offers.store'), [
                'title' => 'Too high',
                'is_active' => 1,
                'total_price' => 16,
                'products' => [
                    ['id' => $cream->id, 'quantity' => 3],
                ],
            ])
            ->assertRedirect(route('admin.offers.create'))
            ->assertSessionHasErrors('total_price');

        $this->assertDatabaseMissing('offers', ['title' => 'Too high']);
    }

    public function test_future_start_date_schedules_offer_instead_of_marking_it_inactive(): void
    {
        $admin = User::factory()->admin()->create();
        $product = $this->createProduct([
            'name' => 'Later Cream',
            'price' => 80,
            'sku' => 'SKU-LATER',
            'barcode' => 'BC-LATER',
            'slug' => 'later-cream',
        ]);
        $second = $this->createProduct([
            'name' => 'Later Mist',
            'price' => 50,
            'sku' => 'SKU-LATER-2',
            'barcode' => 'BC-LATER-2',
            'slug' => 'later-mist',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.offers.store'), [
                'title' => 'Tomorrow Deal',
                'is_active' => 1,
                'total_price' => 80,
                'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
                'products' => [
                    ['id' => $product->id, 'quantity' => 1],
                    ['id' => $second->id, 'quantity' => 1],
                ],
            ])
            ->assertRedirect(route('admin.offers.index'));

        $this->actingAs($admin)
            ->get(route('admin.offers.index'))
            ->assertOk()
            ->assertSee('Tomorrow Deal')
            ->assertSee('Scheduled')
            ->assertDontSee('Inactive');

        $this->post('/logout');

        $this->get(route('offers.index'))
            ->assertOk()
            ->assertDontSee('Tomorrow Deal');
    }

    public function test_admin_products_page_renders_pagination_with_many_products(): void
    {
        $admin = User::factory()->admin()->create();

        for ($i = 1; $i <= 21; $i++) {
            $this->createProduct([
                'name' => "Paged Serum {$i}",
                'sku' => 'SKU-PAGE-'.$i,
                'barcode' => 'BC-PAGE-'.$i,
                'slug' => 'paged-serum-'.$i,
            ]);
        }

        $this->actingAs($admin)
            ->get(route('admin.products.index'))
            ->assertOk()
            ->assertSee('Showing')
            ->assertSee('of')
            ->assertSee('products');
    }

    public function test_admin_can_edit_delivery_region_fee(): void
    {
        $admin = User::factory()->admin()->create();
        $region = $this->createRegion('BRT');

        $this->actingAs($admin)
            ->get('/admin/delivery-regions')
            ->assertOk()
            ->assertSee('Beirut Central');

        $this->actingAs($admin)
            ->put('/admin/delivery-regions/'.$region->id, [
                'name' => 'Beirut Central',
                'code' => 'BRT',
                'fee' => 4.50,
                'description' => $region->description,
                'estimated_days_min' => 1,
                'estimated_days_max' => 2,
                'sort_order' => 1,
                'is_active' => 1,
            ])
            ->assertRedirect(route('admin.delivery-regions.index'));

        $this->assertDatabaseHas('delivery_regions', [
            'id' => $region->id,
            'fee' => 4.50,
        ]);

        $this->actingAs($admin)
            ->put('/admin/delivery-regions/'.$region->id, [
                'name' => 'Beirut Central',
                'code' => 'BRT',
                'fee' => -1,
                'estimated_days_min' => 1,
                'estimated_days_max' => 2,
            ])
            ->assertSessionHasErrors('fee');
    }

    public function test_barcode_service_lookup_and_format(): void
    {
        $product = $this->createProduct(['barcode' => '6221000000123', 'sku' => 'AO-LOOK']);
        $service = app(BarcodeService::class);

        $result = $service->lookup('6221000000123');
        $this->assertNotNull($result);
        $this->assertEquals($product->id, $result['product']->id);
        $this->assertEquals('EAN-13', $service->detectFormat('6221000000123'));

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->get('/admin/barcodes?barcode=6221000000123')
            ->assertOk()
            ->assertSee('AO-LOOK');
    }

    public function test_cart_add_update_remove(): void
    {
        $product = $this->createProduct();
        $user = User::factory()->customer()->create();
        $this->actingAs($user);

        $this->post('/cart', ['product_id' => $product->id, 'quantity' => 2])->assertRedirect();
        $cart = app(CartService::class)->getOrCreateCart($user);
        $this->assertEquals(2, $cart->fresh()->items()->first()->quantity);

        $item = $cart->items()->first();
        $this->patch('/cart/'.$item->id, ['quantity' => 3])->assertRedirect();
        $this->assertEquals(3, $item->fresh()->quantity);

        $this->delete('/cart/'.$item->id)->assertRedirect();
        $this->assertEquals(0, $cart->fresh()->items()->count());
    }

    public function test_guest_cart_merges_on_login(): void
    {
        $product = $this->createProduct(['sku' => 'SKU-MERGE', 'barcode' => 'BC-MERGE']);

        $this->post('/cart', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertRedirect();

        $this->assertEquals(2, app(CartService::class)->count());

        $user = User::factory()->customer()->create([
            'email' => 'merge@example.com',
            'password' => 'password',
        ]);

        $this->post('/login', [
            'email' => 'merge@example.com',
            'password' => 'password',
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
        $userCart = app(CartService::class)->getOrCreateCart($user->fresh());
        $this->assertGreaterThanOrEqual(2, (int) $userCart->items()->sum('quantity'));
    }

    public function test_checkout_reserves_stock_and_is_idempotent(): void
    {
        $product = $this->createProduct(['stock_quantity' => 10]);
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI');

        $this->actingAs($user);
        app(CartService::class)->add($product, 2);

        $payload = [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'idem-token-123',
            'shipping' => [
                'full_name' => $user->name,
                'phone' => '01000000000',
                'line1' => 'Street 1',
                'city' => 'Beirut',
            ],
        ];

        $checkout = app(CheckoutService::class);
        $order1 = $checkout->placeOrder($user, $payload);
        $order2 = $checkout->placeOrder($user, $payload);

        $this->assertEquals($order1->id, $order2->id);
        $this->assertEquals(OrderStatus::PendingApproval, $order1->status);
        $this->assertEquals(2, $product->fresh()->reserved_quantity);
        $this->assertEquals(8, $product->fresh()->availableStock());
        $this->assertEquals(100.0, (float) $order1->items()->first()->unit_price);
    }

    public function test_checkout_never_trusts_client_prices(): void
    {
        $product = $this->createProduct(['price' => 150, 'stock_quantity' => 5]);
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-P');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);

        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'price-token',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
            // Ignored if somehow present:
            'unit_price' => 1,
            'total' => 1,
        ]);

        $this->assertEquals(150.0, (float) $order->items()->first()->unit_price);
        $this->assertEquals(153.0, (float) $order->total); // 150 + 3 delivery
    }

    public function test_approve_converts_reservation_and_reject_releases(): void
    {
        $product = $this->createProduct(['stock_quantity' => 10]);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI2');

        $this->actingAs($user);
        app(CartService::class)->add($product, 3);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'approve-test-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $this->assertEquals(3, $product->fresh()->reserved_quantity);

        app(OrderService::class)->approve($order, $admin);
        $product->refresh();
        $this->assertEquals(0, $product->reserved_quantity);
        $this->assertEquals(7, $product->stock_quantity);
        $this->assertEquals(OrderStatus::Preparing, $order->fresh()->status);

        app(OrderService::class)->undoApprove($order->fresh(), $admin);
        $product->refresh();
        $this->assertEquals(OrderStatus::PendingApproval, $order->fresh()->status);
        $this->assertEquals(3, $product->reserved_quantity);
        $this->assertEquals(10, $product->stock_quantity);
        $this->assertNull($order->fresh()->approved_at);

        $product2 = $this->createProduct(['stock_quantity' => 5, 'sku' => 'SKU-R', 'barcode' => 'BC-R', 'slug' => 'reject-p']);
        app(CartService::class)->add($product2, 2);
        $order2 = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'reject-test-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);
        app(OrderService::class)->reject($order2, $admin, 'Out of season');
        $this->assertEquals(0, $product2->fresh()->reserved_quantity);
        $this->assertEquals(5, $product2->fresh()->stock_quantity);
    }

    public function test_customer_cancel_pending_releases_stock(): void
    {
        $product = $this->createProduct(['stock_quantity' => 6]);
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI3');

        $this->actingAs($user);
        app(CartService::class)->add($product, 2);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'cancel-test-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $this->post('/account/orders/'.$order->id.'/cancel')
            ->assertRedirect(route('account.orders.index'));
        $this->assertEquals(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertEquals(0, $product->fresh()->reserved_quantity);
        $this->assertEquals(6, $product->fresh()->stock_quantity);

        $this->post('/account/orders/'.$order->id.'/cancel')
            ->assertRedirect(route('account.orders.index'))
            ->assertSessionHas('error', 'This order is already cancelled.');
        $this->assertEquals(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_customer_cannot_cancel_after_preparing_starts(): void
    {
        $product = $this->createProduct(['stock_quantity' => 6, 'sku' => 'SKU-PREP-C', 'barcode' => 'BC-PREP-C', 'slug' => 'prep-cancel']);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('PREPC');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'cancel-prep-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        app(OrderService::class)->approve($order, $admin);
        $this->assertEquals(OrderStatus::Preparing, $order->fresh()->status);

        $this->actingAs($user)
            ->post('/account/orders/'.$order->id.'/cancel')
            ->assertForbidden();

        $this->post(route('orders.cancel'), [
            'order_number' => $order->order_number,
            'email' => $order->customer_email,
        ])->assertRedirect()->assertSessionHas('error');

        $this->assertEquals(OrderStatus::Preparing, $order->fresh()->status);
    }

    public function test_customer_can_cancel_pending_order_from_lookup(): void
    {
        $product = $this->createProduct(['stock_quantity' => 4, 'sku' => 'SKU-LOOK-C', 'barcode' => 'BC-LOOK-C', 'slug' => 'lookup-cancel']);
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('LOOKC');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'cancel-lookup-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $this->post('/logout');

        $this->post(route('orders.cancel'), [
            'order_number' => $order->order_number,
            'email' => $order->customer_email,
        ])->assertRedirect(route('account.orders.index'));

        $this->assertEquals(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertEquals(0, $product->fresh()->reserved_quantity);
        $this->assertEquals(4, $product->fresh()->stock_quantity);
    }

    public function test_return_restores_stock_when_resellable(): void
    {
        $product = $this->createProduct(['stock_quantity' => 10]);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI4');

        $this->actingAs($user);
        app(CartService::class)->add($product, 2);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'return-test-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $orders = app(OrderService::class);
        $orders->approve($order, $admin);
        $orders->updateStatus($order->fresh(), OrderStatus::OnTheWay, $admin);
        $orders->updateStatus($order->fresh(), OrderStatus::Delivered, $admin);
        $orders->confirmReturnResellable($order->fresh(), $admin, true, 'Resellable');

        $this->assertEquals(10, $product->fresh()->stock_quantity);
        $this->assertEquals(OrderStatus::Returned, $order->fresh()->status);
    }

    public function test_inventory_never_goes_negative(): void
    {
        $product = $this->createProduct(['stock_quantity' => 2]);
        $admin = User::factory()->admin()->create();

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(InventoryService::class)->adjust(
            $product,
            -5,
            InventoryMovementType::AdjustmentReduce,
            null,
            $admin
        );
    }

    public function test_insufficient_stock_cannot_be_reserved(): void
    {
        $product = $this->createProduct(['stock_quantity' => 1]);
        $user = User::factory()->customer()->create();

        $this->actingAs($user);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(CartService::class)->add($product, 5);
    }

    public function test_customer_cannot_view_other_orders_idor(): void
    {
        $owner = User::factory()->customer()->create();
        $other = User::factory()->customer()->create();
        $order = Order::query()->create([
            'order_number' => 'AO-IDOR-1',
            'user_id' => $owner->id,
            'status' => OrderStatus::PendingApproval,
            'payment_method' => PaymentMethod::CashOnDelivery,
            'payment_status' => PaymentStatus::Pending,
            'subtotal' => 100,
            'total' => 100,
            'customer_name' => $owner->name,
            'customer_email' => $owner->email,
            'customer_phone' => '010',
        ]);

        $this->actingAs($other)->get('/account/orders/'.$order->id)->assertForbidden();
        $this->actingAs($owner)->get('/account/orders/'.$order->id)->assertOk();
    }

    public function test_cost_price_hidden_from_product_array(): void
    {
        $product = $this->createProduct(['cost_price' => 55]);
        $this->assertArrayNotHasKey('cost_price', $product->toArray());
    }

    public function test_admin_can_print_invoice_and_labels(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->customer()->create();
        $product = $this->createProduct(['barcode' => '6221999000111']);

        $order = Order::query()->create([
            'order_number' => 'AO-PRINT-1',
            'user_id' => $owner->id,
            'status' => OrderStatus::Approved,
            'payment_method' => PaymentMethod::CashOnDelivery,
            'payment_status' => PaymentStatus::Pending,
            'subtotal' => 100,
            'total' => 100,
            'customer_name' => $owner->name,
            'customer_email' => $owner->email,
            'customer_phone' => '010',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'quantity' => 1,
            'unit_price' => 100,
            'line_total' => 100,
        ]);

        $this->actingAs($admin)
            ->get('/admin/orders/'.$order->id.'/invoice')
            ->assertOk()
            ->assertSee('AO-PRINT-1');

        $this->actingAs($admin)
            ->get('/admin/orders/'.$order->id.'/packing-slip')
            ->assertOk()
            ->assertSee('Packing Slip');

        $this->actingAs($admin)
            ->get('/admin/barcodes/labels?codes=6221999000111')
            ->assertOk()
            ->assertSee('6221999000111');
    }

    public function test_admin_can_unmark_paid_payment(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $product = $this->createProduct(['stock_quantity' => 4]);

        $order = Order::query()->create([
            'order_number' => 'AO-UNPAY-1',
            'user_id' => $user->id,
            'status' => OrderStatus::PendingApproval,
            'payment_method' => PaymentMethod::WishAccount,
            'payment_status' => PaymentStatus::Paid,
            'subtotal' => 50,
            'total' => 50,
            'customer_name' => $user->name,
            'customer_email' => $user->email,
            'customer_phone' => '010',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'quantity' => 1,
            'unit_price' => 50,
            'line_total' => 50,
        ]);

        $this->actingAs($admin)
            ->post('/admin/orders/'.$order->id.'/unmark-paid')
            ->assertRedirect();

        $this->assertEquals(PaymentStatus::AwaitingConfirmation, $order->fresh()->payment_status);

        Notification::assertSentTo(
            $user,
            OrderPaymentStatusChangedNotification::class,
            function (OrderPaymentStatusChangedNotification $notification) use ($order) {
                return $notification->order->is($order)
                    && $notification->from === PaymentStatus::Paid
                    && $notification->to === PaymentStatus::AwaitingConfirmation;
            }
        );
    }

    public function test_customer_is_notified_when_admin_undoes_approval(): void
    {
        Notification::fake();

        $product = $this->createProduct(['stock_quantity' => 10]);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-UNDO-NOTIFY');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'undo-notify-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        app(OrderService::class)->approve($order, $admin);
        Notification::fake();

        app(OrderService::class)->undoApprove($order->fresh(), $admin);

        Notification::assertSentTo(
            $user,
            OrderStatusChangedNotification::class,
            function (OrderStatusChangedNotification $notification) use ($order) {
                return $notification->order->is($order)
                    && $notification->from === OrderStatus::Preparing
                    && $notification->to === OrderStatus::PendingApproval;
            }
        );
    }

    public function test_admin_can_reject_some_items_then_approve_rest(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-PARTIAL');
        $productA = $this->createProduct(['stock_quantity' => 10, 'sku' => 'SKU-A1', 'barcode' => 'BC-A1', 'slug' => 'partial-a']);
        $productB = $this->createProduct(['stock_quantity' => 10, 'sku' => 'SKU-B1', 'barcode' => 'BC-B1', 'slug' => 'partial-b']);

        $this->actingAs($user);
        app(CartService::class)->add($productA, 2);
        app(CartService::class)->add($productB, 1);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'partial-reject-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $rejectItem = $order->items()->where('product_id', $productB->id)->firstOrFail();

        $this->actingAs($admin)
            ->post('/admin/orders/'.$order->id.'/reject-items', [
                'items' => [
                    ['id' => $rejectItem->id, 'reason' => 'Out of stock shade'],
                ],
            ])
            ->assertRedirect();

        $order->refresh();
        $this->assertTrue($rejectItem->fresh()->isRejected());
        $this->assertEquals(0, $productB->fresh()->reserved_quantity);
        $this->assertEquals(2, $productA->fresh()->reserved_quantity);
        $this->assertEquals(OrderStatus::PendingApproval, $order->status);

        app(OrderService::class)->approve($order->fresh(), $admin);

        $this->assertEquals(OrderStatus::Preparing, $order->fresh()->status);
        $this->assertEquals(0, $productA->fresh()->reserved_quantity);
        $this->assertEquals(8, $productA->fresh()->stock_quantity);
        $this->assertEquals(10, $productB->fresh()->stock_quantity);
    }

    public function test_report_revenue_excludes_cancelled_refunded_and_returned_orders(): void
    {
        $user = User::factory()->customer()->create();
        $product = $this->createProduct(['stock_quantity' => 20]);

        $makeOrder = function (string $number, OrderStatus $status, float $total, PaymentStatus $payment = PaymentStatus::Paid) use ($user, $product) {
            $order = Order::query()->create([
                'order_number' => $number,
                'user_id' => $user->id,
                'status' => $status,
                'payment_method' => PaymentMethod::CashOnDelivery,
                'payment_status' => $payment,
                'subtotal' => $total,
                'total' => $total,
                'customer_name' => $user->name,
                'customer_email' => $user->email,
                'customer_phone' => '010',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $product->name,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'quantity' => 1,
                'unit_price' => $total,
                'line_total' => $total,
            ]);

            return $order;
        };

        $makeOrder('AO-REV-OK', OrderStatus::Delivered, 100);
        $makeOrder('AO-REV-PREP', OrderStatus::Preparing, 40);
        $makeOrder('AO-REV-CANCEL', OrderStatus::Cancelled, 70);
        $makeOrder('AO-REV-REJECT', OrderStatus::Rejected, 55);
        $makeOrder('AO-REV-RETURN', OrderStatus::Returned, 90);
        $makeOrder('AO-REV-REFUND', OrderStatus::Refunded, 80);
        $makeOrder('AO-REV-PAYFAIL', OrderStatus::Delivered, 25, PaymentStatus::Failed);
        $makeOrder('AO-REV-PAYREF', OrderStatus::Delivered, 35, PaymentStatus::Refunded);

        $stats = app(ReportService::class)->dashboardStats();
        $this->assertEquals(140.0, $stats['revenue_today']);
        $this->assertEquals(140.0, $stats['revenue_month']);

        $sales = app(ReportService::class)->salesByDay(1);
        $this->assertEquals(140.0, (float) $sales->sum('revenue'));
        $this->assertEquals(2, (int) $sales->sum('orders'));

        $top = app(ReportService::class)->topProducts(5);
        $this->assertEquals(2, (int) $top->first()->qty);
        $this->assertEquals(140.0, (float) $top->first()->revenue);
    }

    public function test_admin_dashboard_shows_auto_profit_statistics(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertDontSee('Profit calculator')
            ->assertDontSee('Selling price')
            ->assertSee('Profit today')
            ->assertSee('Profit this month')
            ->assertSee('Profit this year');
    }

    public function test_dashboard_profit_subtracts_item_cost_from_revenue(): void
    {
        $user = User::factory()->customer()->create();
        $product = $this->createProduct(['price' => 100, 'cost_price' => 40, 'stock_quantity' => 5]);

        $order = Order::query()->create([
            'order_number' => 'AO-PROFIT-1',
            'user_id' => $user->id,
            'status' => OrderStatus::Delivered,
            'payment_method' => PaymentMethod::CashOnDelivery,
            'payment_status' => PaymentStatus::Paid,
            'subtotal' => 200,
            'total' => 205,
            'customer_name' => $user->name,
            'customer_email' => $user->email,
            'customer_phone' => '010',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'quantity' => 2,
            'unit_price' => 100,
            'line_total' => 200,
            'unit_cost' => 40,
        ]);

        $profit = app(ReportService::class)->profitBetween(now()->startOfDay(), now()->endOfDay());
        $stats = app(ReportService::class)->dashboardStats();

        $this->assertEquals(125.0, $profit);
        $this->assertEquals(125.0, $stats['profit_today']);
        $this->assertEquals(125.0, $stats['profit_month']);
        $this->assertEquals(125.0, $stats['profit_year']);
    }

    public function test_admins_are_notified_when_customer_cancels_order(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create(['is_active' => true]);
        $inactiveAdmin = User::factory()->admin()->create(['is_active' => false]);
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-CANCEL-NOTIFY');
        $product = $this->createProduct(['stock_quantity' => 5]);

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'cancel-notify-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        Notification::fake();

        $this->actingAs($user)
            ->post('/account/orders/'.$order->id.'/cancel')
            ->assertRedirect(route('account.orders.index'));

        $this->assertEquals(OrderStatus::Cancelled, $order->fresh()->status);

        Notification::assertSentTo($admin, OrderCancelledByCustomerNotification::class);
        Notification::assertNotSentTo($inactiveAdmin, OrderCancelledByCustomerNotification::class);
        Notification::assertNotSentTo($user, OrderCancelledByCustomerNotification::class);
    }

    public function test_google_auth_redirects_to_google(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);

        Socialite::fake('google');

        $this->get('/auth/google')
            ->assertRedirect();
    }

    public function test_google_auth_creates_customer_and_logs_in(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create(['is_active' => true]);

        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);

        Socialite::fake('google', SocialiteUser::fake([
            'id' => 'google-user-1',
            'name' => 'Google Customer',
            'email' => 'google.customer@example.com',
            'avatar' => 'https://example.com/a.jpg',
        ]));

        $this->get('/auth/google/callback')
            ->assertRedirect('/');

        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'google.customer@example.com',
            'google_id' => 'google-user-1',
            'name' => 'Google Customer',
        ]);
        Notification::assertSentTo($admin, NewUserRegisteredNotification::class);
    }

    public function test_google_auth_rejects_existing_email_with_password_account(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);

        $user = User::factory()->customer()->create([
            'email' => 'existing@example.com',
            'name' => 'Existing User',
            'google_id' => null,
        ]);
        $originalPassword = $user->password;

        Socialite::fake('google', SocialiteUser::fake([
            'id' => 'google-user-2',
            'name' => 'Existing User Google',
            'email' => 'existing@example.com',
        ]));

        $this->get('/auth/google/callback')
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull($user->fresh()->google_id);
        $this->assertSame($originalPassword, $user->fresh()->password);
    }

    public function test_google_auth_allows_returning_google_user_without_changing_password(): void
    {
        config([
            'services.google.client_id' => 'test-client-id',
            'services.google.client_secret' => 'test-client-secret',
            'services.google.redirect' => 'http://localhost/auth/google/callback',
        ]);

        $user = User::factory()->customer()->create([
            'email' => 'google.return@example.com',
            'name' => 'Return User',
            'google_id' => 'google-user-return',
        ]);
        $originalPassword = $user->password;

        Socialite::fake('google', SocialiteUser::fake([
            'id' => 'google-user-return',
            'name' => 'Return User Updated',
            'email' => 'google.return@example.com',
        ]));

        $this->get('/auth/google/callback')
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame($originalPassword, $user->fresh()->password);
        $this->assertSame('Return User Updated', $user->fresh()->name);
    }

    public function test_cancel_after_approval_restores_sold_stock(): void
    {
        $product = $this->createProduct(['stock_quantity' => 8]);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-CANCEL-SOLD');

        $this->actingAs($user);
        app(CartService::class)->add($product, 3);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'cancel-after-approve-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $orders = app(OrderService::class);
        $orders->approve($order, $admin);

        $this->assertEquals(5, $product->fresh()->stock_quantity);
        $this->assertEquals(0, $product->fresh()->reserved_quantity);

        $orders->cancel($order->fresh(), $admin, 'Customer changed mind');

        $this->assertEquals(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertEquals(8, $product->fresh()->stock_quantity);
        $this->assertEquals(0, $product->fresh()->reserved_quantity);
    }

    public function test_pending_approval_order_can_be_marked_paid(): void
    {
        $product = $this->createProduct(['stock_quantity' => 5]);
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-PAID-PENDING');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);
        $order = app(CheckoutService::class)->placeOrder($user, [
            'customer_phone' => '01000000000',
            'payment_method' => PaymentMethod::WishAccount->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'mark-paid-pending-1',
            'shipping' => ['full_name' => $user->name, 'phone' => '010', 'line1' => 'A', 'city' => 'Beirut'],
        ]);

        $this->assertEquals(OrderStatus::PendingApproval, $order->status);
        $this->assertTrue($order->canMarkAsPaid());

        $paid = app(OrderService::class)->markPaid($order, null, 'Wish payment confirmed');
        $this->assertEquals(PaymentStatus::Paid, $paid->payment_status);
    }

    public function test_admin_can_toggle_delivery_region_visibility_from_the_list(): void
    {
        $admin = User::factory()->admin()->create();
        $beirut = $this->createRegion('BRT');
        $metn = $this->createRegion('MET');
        $metn->update(['name' => 'Metn & Coastal Suburbs']);

        $this->actingAs($admin)
            ->from(route('admin.delivery-regions.index'))
            ->patch(route('admin.delivery-regions.visibility'), [
                'is_active' => [
                    $beirut->id => '1',
                    $metn->id => '0',
                ],
            ])
            ->assertRedirect(route('admin.delivery-regions.index'))
            ->assertSessionHas('success');

        $this->assertFalse($metn->fresh()->is_active);
        $this->assertTrue($beirut->fresh()->is_active);

        $this->actingAs($admin)
            ->from(route('admin.delivery-regions.index'))
            ->patch(route('admin.delivery-regions.visibility'), [
                'is_active' => [
                    $beirut->id => '0',
                    $metn->id => '0',
                ],
            ])
            ->assertRedirect(route('admin.delivery-regions.index'))
            ->assertSessionHas('error');

        $this->assertTrue($beirut->fresh()->is_active);
        $this->assertFalse($metn->fresh()->is_active);

        $this->actingAs($admin)
            ->from(route('admin.delivery-regions.index'))
            ->patch(route('admin.delivery-regions.visibility'), [
                'is_active' => [
                    $beirut->id => '1',
                    $metn->id => '1',
                ],
            ])
            ->assertRedirect(route('admin.delivery-regions.index'));

        $this->assertTrue($metn->fresh()->is_active);
    }

    public function test_inactive_delivery_region_is_rejected_at_checkout(): void
    {
        $product = $this->createProduct();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-INACTIVE');
        $region->update(['is_active' => false]);

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);

        $this->post('/checkout', [
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'inactive-region-1',
            'terms_agreed' => '1',
            'shipping' => [
                'full_name' => $user->name,
                'phone' => '01000000000',
                'line1' => 'Street 1',
                'city' => 'Beirut',
            ],
        ])->assertSessionHasErrors('delivery_region_id');
    }

    public function test_checkout_requires_a_delivery_region_and_shows_it_above_place_order(): void
    {
        $product = $this->createProduct();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-CHOOSE');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);

        $html = $this->get('/checkout')
            ->assertOk()
            ->assertSee('Choose a delivery region before placing your order')
            ->assertSee($region->name)
            ->getContent();

        $deliveryPos = strpos($html, 'name="delivery_region_id"');
        $submitPos = strpos($html, __('storefront.place_order'));
        $this->assertNotFalse($deliveryPos);
        $this->assertNotFalse($submitPos);
        $this->assertLessThan($submitPos, $deliveryPos);
        $this->assertStringNotContainsString('checked', substr($html, $deliveryPos, 400));

        $this->post('/checkout', [
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'idempotency_token' => 'missing-region-1',
            'terms_agreed' => '1',
            'shipping' => [
                'full_name' => $user->name,
                'phone' => '01000000000',
                'line1' => 'Street 1',
                'city' => 'Beirut',
            ],
        ])->assertSessionHasErrors('delivery_region_id');
    }

    public function test_checkout_requires_order_agreement(): void
    {
        $product = $this->createProduct();
        $user = User::factory()->customer()->create();
        $region = $this->createRegion('BEI-TERMS');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);

        $this->post('/checkout', [
            'payment_method' => PaymentMethod::CashOnDelivery->value,
            'delivery_region_id' => $region->id,
            'idempotency_token' => 'terms-missing-1',
            'shipping' => [
                'full_name' => $user->name,
                'phone' => '01000000000',
                'line1' => 'Street 1',
                'city' => 'Beirut',
            ],
        ])->assertSessionHasErrors('terms_agreed');
    }

    public function test_invalid_coupon_is_rejected_on_apply(): void
    {
        $product = $this->createProduct();
        $user = User::factory()->customer()->create();
        $this->createRegion('BEI-COUPON');

        $this->actingAs($user);
        app(CartService::class)->add($product, 1);

        $this->from('/checkout')
            ->post('/checkout/coupon', ['coupon_code' => 'NOTREAL'])
            ->assertRedirect('/checkout')
            ->assertSessionHasErrors('coupon')
            ->assertSessionMissing('checkout_coupon');
    }

    public function test_cart_batch_add_is_atomic(): void
    {
        $product = $this->createProduct([
            'has_variants' => true,
            'stock_quantity' => 0,
        ]);

        $okVariant = $product->variants()->create([
            'name' => 'Shade A',
            'sku' => 'VAR-A-'.uniqid(),
            'stock_quantity' => 2,
            'reserved_quantity' => 0,
            'is_active' => true,
            'price' => 20,
        ]);

        $oosVariant = $product->variants()->create([
            'name' => 'Shade B',
            'sku' => 'VAR-B-'.uniqid(),
            'stock_quantity' => 0,
            'reserved_quantity' => 0,
            'is_active' => true,
            'price' => 20,
        ]);

        $this->postJson('/cart/batch', [
            'product_id' => $product->id,
            'items' => [
                ['product_variant_id' => $okVariant->id, 'quantity' => 1],
                ['product_variant_id' => $oosVariant->id, 'quantity' => 1],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_product_page_exposes_seo_meta(): void
    {
        $product = $this->createProduct([
            'name' => 'SEO Serum',
            'slug' => 'seo-serum',
            'sku' => 'SKU-SEO',
            'barcode' => 'BC-SEO',
            'meta_title' => 'SEO Serum Title',
            'meta_description' => 'SEO serum description for search.',
            'short_description' => 'Short blurb',
        ]);

        $this->get('/products/seo-serum')
            ->assertOk()
            ->assertSee('SEO Serum Title', false)
            ->assertSee('SEO serum description for search.', false)
            ->assertSee('<meta name="description"', false)
            ->assertSee('property="og:title"', false);
    }

    public function test_admin_product_form_does_not_leak_alpine_javascript(): void
    {
        $admin = User::factory()->admin()->create();

        $html = $this->actingAs($admin)
            ->get(route('admin.products.create'))
            ->assertOk()
            ->assertSee('Save product', false)
            ->assertSee('AI Import', false)
            ->assertSee('x-data="productForm(', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'AI Import'));

        $this->assertMatchesRegularExpression(
            '/<script nonce="[^"]+">\s*document\.addEventListener\(\'alpine:init\'/',
            $html
        );

        $formStart = strpos($html, 'x-data="productForm(');
        $this->assertNotFalse($formStart);
        $tabBar = strpos($html, 'flex flex-wrap gap-2 mb-4 text-sm', $formStart);
        $this->assertNotFalse($tabBar, 'Expected product form tab bar after x-data.');
        $between = substr($html, $formStart, $tabBar - $formStart);
        $this->assertStringNotContainsString('enableVariants', $between);
        $this->assertStringNotContainsString('img.file', $between);
        $this->assertStringNotContainsString('syncImageFileInputs', $between);
    }

    public function test_admin_can_attach_multiple_images_to_a_product_and_variant(): void
    {
        Storage::fake('public');
        $admin = User::factory()->admin()->create();
        $jpeg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==');

        $this->actingAs($admin)
            ->post('/admin/products', [
                'name' => 'Gallery Serum',
                'barcode' => '6229990000771',
                'price' => 40,
                'cost_price' => 12,
                'stock_quantity' => 5,
                'status' => 'active',
                'visibility' => 'public',
                'track_inventory' => 1,
                'images' => [
                    UploadedFile::fake()->createWithContent('gallery-one.jpg', $jpeg),
                    UploadedFile::fake()->createWithContent('gallery-two.jpg', $jpeg),
                ],
            ])
            ->assertRedirect(route('admin.products.index'));

        $product = Product::query()->where('name', 'Gallery Serum')->firstOrFail();
        $this->assertCount(2, $product->images);
        $this->assertTrue($product->images->every(fn (ProductImage $image) => $image->product_variant_id === null));

        $this->get('/products/'.$product->slug)
            ->assertOk()
            ->assertSee(basename($product->images[0]->path), false)
            ->assertSee(basename($product->images[1]->path), false);

        $this->actingAs($admin)
            ->post('/admin/products', [
                'name' => 'Shade Duo',
                'price' => 22,
                'cost_price' => 8,
                'status' => 'active',
                'visibility' => 'public',
                'track_inventory' => 1,
                'images' => [
                    UploadedFile::fake()->createWithContent('product-fallback.jpg', $jpeg),
                ],
                'variants_json' => json_encode([
                    [
                        'name' => 'Ivory',
                        'barcode' => '6229990000772',
                        'price' => 22,
                        'stock_quantity' => 3,
                        'is_active' => true,
                        'is_default' => true,
                    ],
                    [
                        'name' => 'Sand',
                        'barcode' => '6229990000773',
                        'price' => 24,
                        'stock_quantity' => 2,
                        'is_active' => true,
                        'is_default' => false,
                    ],
                ]),
                'variant_images' => [
                    0 => [
                        UploadedFile::fake()->createWithContent('ivory-a.jpg', $jpeg),
                        UploadedFile::fake()->createWithContent('ivory-b.jpg', $jpeg),
                    ],
                ],
            ])
            ->assertRedirect(route('admin.products.index'));

        $duo = Product::query()->where('name', 'Shade Duo')->with(['images', 'variants.images'])->firstOrFail();
        $this->assertCount(1, $duo->images);
        $ivory = $duo->variants->firstWhere('name', 'Ivory');
        $sand = $duo->variants->firstWhere('name', 'Sand');
        $this->assertInstanceOf(ProductVariant::class, $ivory);
        $this->assertInstanceOf(ProductVariant::class, $sand);
        $this->assertCount(2, $ivory->images);
        $this->assertCount(0, $sand->images);
        $this->assertNotNull($ivory->image_path);
        $this->assertSame($ivory->images->first()->path, $ivory->primaryImagePath());

        $page = $this->get('/products/'.$duo->slug);
        $page->assertOk()
            ->assertSee(basename($ivory->images[0]->path), false)
            ->assertSee(basename($ivory->images[1]->path), false)
            ->assertSee(basename($duo->images->first()->path), false);
    }

    public function test_variant_image_path_column_still_works_as_primary_fallback(): void
    {
        $product = $this->createProduct([
            'has_variants' => true,
            'stock_quantity' => 0,
        ]);

        $variant = $product->variants()->create([
            'name' => 'Classic',
            'sku' => 'VAR-IMG-'.uniqid(),
            'image_path' => 'products/legacy.jpg',
            'stock_quantity' => 2,
            'reserved_quantity' => 0,
            'is_active' => true,
            'is_default' => true,
            'price' => 20,
        ]);

        $this->assertSame('products/legacy.jpg', $variant->primaryImagePath());
        $this->assertSame('products/legacy.jpg', $product->fresh()->load('activeVariants')->primaryImagePath());
    }
}
