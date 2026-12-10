<?php

namespace Database\Seeders;

use App\Modules\Cart\Services\CartService;
use App\Modules\Catalog\Enums\OfferStatus;
use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Services\CheckoutService;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserAddress;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Sellers\Enums\DocumentStatus;
use App\Modules\Sellers\Enums\DocumentType;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Enums\StoreStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Modules\Sellers\Models\Store;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * A small FICTIONAL marketplace for development and demos: accounts,
 * sellers, stores, a nested category tree with specs, fictional brands,
 * products with variants, competing offers and stock.
 *
 * Every person, business, brand, product and price here is invented and is
 * labelled "تجريبي". Idempotent: re-running updates instead of duplicating.
 * Refuses to run in production.
 */
class DemoMarketplaceSeeder extends Seeder
{
    public const PASSWORD = 'Demo12345';

    public const TAG = 'تجريبي';

    private const NOTE = 'منتج تجريبي: بيانات وهمية لأغراض التطوير والعرض فقط.';

    /** @var array<string, Category> */
    private array $categories = [];

    /** @var array<string, Brand> */
    private array $brands = [];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo data must never be seeded in production.');
        }

        DB::transaction(function () {
            $this->accounts();
            $this->categoryTree();
            $this->attributes();
            $this->brands();
            $stores = $this->sellersAndStores();
            $this->products($stores);
            $this->pendingProduct($stores);
            $this->staffAndApplicants($stores);
            $this->customerAndOrders();
        });
    }

    /**
     * The demo customer gets an address, a fictional coupon exists, and two
     * sample orders go through the real checkout: one delivered and
     * completed, one waiting for the stores. Only on the first run.
     */
    private function customerAndOrders(): void
    {
        Coupon::updateOrCreate(['code' => 'DEMO10'], [
            'description_ar' => 'خصم 10٪ (كود '.self::TAG.')',
            'type' => 'percent',
            'value' => 10,
            'max_discount_minor' => 5_000_000,
            'min_subtotal_minor' => 10_000_000,
            'per_user_limit' => 100,
        ]);

        $customer = User::where('phone', '+963999000021')->firstOrFail();
        if (Order::where('user_id', $customer->id)->exists()) {
            return;
        }

        $address = new UserAddress([
            'label' => 'البيت',
            'recipient_name' => 'زبون تجريبي',
            'phone' => $customer->phone,
            'city' => 'دمشق',
            'area' => 'المزة',
            'street' => 'شارع تجريبي',
            'details' => 'عنوان '.self::TAG,
        ]);
        $address->user()->associate($customer);
        $address->is_default = true;
        $address->save();

        $cart = app(CartService::class);
        $checkout = app(CheckoutService::class);
        $orders = app(OrderService::class);
        $offer = fn (string $sku, string $store) => SellerOffer::whereHas('variant', fn ($q) => $q->where('sku', 'DEMO-'.$sku))
            ->whereHas('store', fn ($q) => $q->where('slug', 'demo-'.$store))->firstOrFail()->id;

        // 1. Delivered and completed.
        $cart->add($customer, $offer('BRD-BUDS-BLK', 'amal'), 1);
        $cart->add($customer, $offer('SOUQ-OIL-1L', 'souq'), 2);
        [$done] = $checkout->place($customer, ['address_id' => $address->id, 'payment_method' => 'cod'], 'demo-order-1');
        foreach ($done->sellerOrders as $part) {
            foreach (['confirmed', 'shipped', 'delivered'] as $status) {
                $orders->transition($part, SellerOrderStatus::from($status), 'seller', $part->store->seller->owner);
            }
            $orders->transition($part->refresh(), SellerOrderStatus::Completed, 'customer', $customer);
        }

        // 2. Just placed, with the demo coupon: waiting for the stores.
        $cart->add($customer, $offer('NOVA-X5-128-BLK', 'noor'), 1);
        $cart->add($customer, $offer('YSM-SHIRT-M-WHT', 'bayt'), 2);
        $checkout->place($customer, ['address_id' => $address->id, 'payment_method' => 'cod', 'coupon_code' => 'DEMO10'], 'demo-order-2');
    }

    private function accounts(): void
    {
        $this->user('0999000001', 'مدير المنصة (تجريبي)', RoleName::SuperAdmin);
        $this->user('0999000002', 'موظف دعم (تجريبي)', RoleName::Support);
        $this->user('0999000021', 'زبون تجريبي', RoleName::Customer);
    }

    private function user(string $phone, string $name, RoleName $role): User
    {
        $e164 = '+963'.substr($phone, 1);
        $user = User::updateOrCreate(['phone' => $e164], ['name' => $name, 'password' => self::PASSWORD]);
        $user->forceFill(['phone_verified_at' => $user->phone_verified_at ?? now()])->save();
        $user->assignRole($role);

        return $user;
    }

    private function categoryTree(): void
    {
        $tree = [
            ['electronics', 'إلكترونيات', 'Electronics', 'devices', [
                ['phones', 'هواتف محمولة', 'Mobile phones', 'smartphone'],
                ['laptops', 'حواسيب محمولة', 'Laptops', 'laptop'],
                ['headphones', 'سماعات', 'Headphones', 'headphones'],
                ['smartwatches', 'ساعات ذكية', 'Smartwatches', 'watch'],
            ]],
            ['fashion', 'أزياء', 'Clothing', 'checkroom', [
                ['men', 'رجالي', 'Men', 'man'],
                ['women', 'نسائي', 'Women', 'woman'],
                ['kids-fashion', 'أطفال', 'Kids', 'child_care'],
            ]],
            ['home-kitchen', 'المنزل والمطبخ', 'Home & Kitchen', 'kitchen', [
                ['cookware', 'أدوات الطبخ', 'Cookware', 'skillet'],
                ['small-appliances', 'أجهزة منزلية صغيرة', 'Small appliances', 'blender'],
            ]],
            ['beauty', 'الجمال والعناية', 'Beauty & Personal Care', 'spa', []],
            ['sports', 'رياضة', 'Sports', 'sports_soccer', []],
            ['kids', 'الأطفال والألعاب', 'Children & Toys', 'toys', []],
            ['books', 'كتب وقرطاسية', 'Books & Stationery', 'menu_book', []],
            ['automotive', 'السيارات', 'Automotive', 'directions_car', []],
            ['supermarket', 'سوبرماركت', 'Supermarket', 'local_grocery_store', [
                ['drinks', 'مشروبات', 'Drinks', 'local_cafe'],
                ['pantry', 'مواد غذائية', 'Pantry', 'kitchen'],
            ]],
            ['furniture', 'أثاث', 'Furniture', 'chair', []],
        ];

        foreach ($tree as $i => [$slug, $ar, $en, $icon, $children]) {
            $parent = $this->category($slug, $ar, $en, $icon, $i, null);
            foreach ($children as $j => [$cSlug, $cAr, $cEn, $cIcon]) {
                $this->category($cSlug, $cAr, $cEn, $cIcon, $j, $parent);
            }
        }
    }

    private function category(string $slug, string $ar, string $en, string $icon, int $sort, ?Category $parent): Category
    {
        return $this->categories[$slug] = Category::updateOrCreate(['slug' => $slug], [
            'parent_id' => $parent?->id,
            'name_ar' => $ar,
            'name_en' => $en,
            'icon' => $icon,
            'sort_order' => $sort,
            'is_active' => true,
        ]);
    }

    /** Specs per category: what comparison and filters use. */
    private function attributes(): void
    {
        $specs = [
            'phones' => [
                ['ram', 'الذاكرة العشوائية', 'RAM', 'number', 'GB', 'higher', true],
                ['storage', 'سعة التخزين', 'Storage', 'number', 'GB', 'higher', true],
                ['processor', 'المعالج', 'Processor', 'text', null, null, false],
                ['display', 'حجم الشاشة', 'Display', 'number', 'inch', null, true],
                ['battery', 'البطارية', 'Battery', 'number', 'mAh', 'higher', true],
                ['camera', 'الكاميرا الخلفية', 'Main camera', 'number', 'MP', 'higher', false],
            ],
            'laptops' => [
                ['ram', 'الذاكرة العشوائية', 'RAM', 'number', 'GB', 'higher', true],
                ['storage', 'سعة التخزين', 'Storage', 'number', 'GB', 'higher', true],
                ['processor', 'المعالج', 'Processor', 'text', null, null, false],
                ['display', 'حجم الشاشة', 'Display', 'number', 'inch', null, true],
                ['weight', 'الوزن', 'Weight', 'number', 'kg', 'lower', false],
            ],
            'headphones' => [
                ['battery_hours', 'عمر البطارية', 'Battery life', 'number', 'h', 'higher', false],
                ['noise_cancelling', 'عزل الضجيج', 'Noise cancelling', 'boolean', null, null, true],
                ['connection', 'نوع الاتصال', 'Connection', 'option', null, null, true],
            ],
        ];

        foreach ($specs as $category => $list) {
            foreach ($list as $i => [$code, $ar, $en, $type, $unit, $better, $filterable]) {
                ProductAttribute::updateOrCreate(
                    ['category_id' => $this->categories[$category]->id, 'code' => $code],
                    [
                        'name_ar' => $ar, 'name_en' => $en, 'type' => $type, 'unit' => $unit,
                        'better' => $better, 'is_filterable' => $filterable, 'is_comparable' => true,
                        // Can't submit a phone or laptop without these.
                        'is_required' => in_array($code, ['ram', 'storage'], true),
                        'options' => $code === 'connection' ? ['بلوتوث', 'سلكي', 'بلوتوث وسلكي'] : null,
                        'sort_order' => $i,
                    ],
                );
            }
        }
    }

    /** Invented brand names: no real trademarks in demo data. */
    private function brands(): void
    {
        foreach ([
            ['nova', 'نوفا', 'Nova'],
            ['sham-tech', 'شام تك', 'ShamTech'],
            ['qasioun', 'قاسيون', 'Qasioun'],
            ['yasmin', 'ياسمين', 'Yasmin'],
            ['barada', 'بردى', 'Barada'],
        ] as [$slug, $ar, $en]) {
            $this->brands[$slug] = Brand::updateOrCreate(['slug' => $slug], ['name_ar' => $ar, 'name_en' => $en, 'is_active' => true]);
        }
    }

    /** @return array<string, Store> */
    private function sellersAndStores(): array
    {
        $defs = [
            'amal' => ['0999000011', 'صاحب متجر الأمل', 'company', 'شركة الأمل للتجارة', 'متجر الأمل للإلكترونيات', 'دمشق', 'المزة، شارع الفيلات الغربية'],
            'noor' => ['0999000012', 'صاحبة متجر النور', 'individual', 'نور الحلبي', 'النور ديجيتال', 'حلب', 'العزيزية'],
            'bayt' => ['0999000013', 'صاحب بيت الأناقة', 'company', 'بيت الأناقة للألبسة', 'بيت الأناقة', 'دمشق', 'الصالحية'],
            'souq' => ['0999000014', 'صاحب سوق الضيعة', 'individual', 'سامر العلي', 'سوق الضيعة', 'حمص', 'الحمرا'],
        ];

        $admin = User::where('phone', '+963999000001')->firstOrFail();
        $stores = [];
        foreach ($defs as $key => [$phone, $ownerName, $type, $legal, $storeName, $city, $address]) {
            $owner = $this->user($phone, $ownerName.' ('.self::TAG.')', RoleName::Seller);

            $seller = Seller::firstOrNew(['owner_id' => $owner->id]);
            $seller->fill([
                'type' => $type,
                'legal_name' => $legal.' ('.self::TAG.')',
                'contact_phone' => $owner->phone,
                'city' => $city,
                'address' => $address,
            ]);
            $seller->forceFill([
                'status' => SellerStatus::Approved,
                'reviewed_by' => $admin->id,
                'reviewed_at' => $seller->reviewed_at ?? now(),
            ])->save();

            $store = Store::firstOrNew(['slug' => 'demo-'.$key]);
            $store->fill([
                'name' => $storeName,
                'description' => 'متجر '.self::TAG.' لأغراض التطوير، ليس متجراً حقيقياً.',
                'city' => $city,
                'address' => $address,
                'phone' => $owner->phone,
                'return_policy' => 'إرجاع خلال 7 أيام بحالة المنتج الأصلية (سياسة تجريبية).',
            ]);
            $store->seller()->associate($seller);
            $store->forceFill(['status' => StoreStatus::Active])->save();
            $store->members()->syncWithoutDetaching([$owner->id => ['role' => StoreRole::Owner->value]]);

            Warehouse::updateOrCreate(['code' => 'DEMO-'.strtoupper($key)], [
                'store_id' => $store->id,
                'name' => 'مستودع '.$storeName,
                'city' => $city,
                'address' => $address,
            ]);
            $stores[$key] = $store;
        }

        return $stores;
    }

    /**
     * A store manager and a staff member in متجر الأمل, and one application
     * waiting for review, so the review flow can be tried right away.
     *
     * @param  array<string, Store>  $stores
     */
    private function staffAndApplicants(array $stores): void
    {
        $manager = $this->user('0999000016', 'مديرة متجر الأمل ('.self::TAG.')', RoleName::Seller);
        $staff = $this->user('0999000017', 'موظف متجر الأمل ('.self::TAG.')', RoleName::Seller);
        $stores['amal']->members()->syncWithoutDetaching([
            $manager->id => ['role' => StoreRole::Manager->value, 'permissions' => json_encode([])],
            $staff->id => ['role' => StoreRole::Staff->value, 'permissions' => json_encode(['orders.process', 'inventory.manage'])],
        ]);

        // An applicant, not yet a seller: still only a customer.
        $applicant = $this->user('0999000015', 'متقدّم للبيع ('.self::TAG.')', RoleName::Customer);
        $seller = Seller::firstOrNew(['owner_id' => $applicant->id]);
        $seller->fill([
            'type' => 'company',
            'legal_name' => 'شركة الياسمين للعطور ('.self::TAG.')',
            'commercial_register_no' => 'DEMO-CR-0015',
            'contact_phone' => $applicant->phone,
            'city' => 'اللاذقية',
            'address' => 'شارع بغداد (عنوان '.self::TAG.')',
        ]);
        $seller->forceFill(['status' => SellerStatus::Pending])->save();

        if (! $seller->documents()->exists()) {
            $path = "sellers/{$seller->id}/demo-commercial-register.pdf";
            Storage::disk('private')->put($path, self::demoPdf('DEMO - fictional commercial register'));
            $document = new SellerDocument([
                'type' => DocumentType::CommercialRegister,
                'disk' => 'private',
                'path' => $path,
                'original_name' => 'سجل تجاري تجريبي.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => Storage::disk('private')->size($path),
            ]);
            $document->seller()->associate($seller);
            $document->forceFill(['status' => DocumentStatus::Pending])->save();
        }
    }

    /** A tiny valid one-page PDF with one line of text. */
    private static function demoPdf(string $text): string
    {
        $stream = "BT /F1 18 Tf 50 750 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** @param array<string, Store> $stores */
    private function products(array $stores): void
    {
        // [slug, category, brand, ar, en, specs, variants: [sku, title, options, [store => [price, was, stock]]]]
        $catalog = [
            ['nova-x5', 'phones', 'nova', 'هاتف نوفا X5', 'Nova X5 phone',
                ['ram' => 8, 'processor' => 'نوفا N8 ثماني النواة', 'display' => 6.6, 'battery' => 5000, 'camera' => 50],
                [
                    ['NOVA-X5-128-BLK', '128GB · أسود', ['storage' => '128GB', 'color' => 'أسود'], ['storage' => 128],
                        ['amal' => [1950000, 2150000, 12], 'noor' => [1890000, null, 4]]],
                    ['NOVA-X5-256-BLU', '256GB · أزرق', ['storage' => '256GB', 'color' => 'أزرق'], ['storage' => 256],
                        ['amal' => [2250000, null, 6]]],
                ]],
            ['nova-x3', 'phones', 'nova', 'هاتف نوفا X3', 'Nova X3 phone',
                ['ram' => 4, 'storage' => 64, 'processor' => 'نوفا N5', 'display' => 6.5, 'battery' => 4500, 'camera' => 13],
                [['NOVA-X3-64', '64GB', ['storage' => '64GB'], [], ['noor' => [990000, 1100000, 20]]]]],
            ['shamtech-s12', 'phones', 'sham-tech', 'هاتف شام تك S12', 'ShamTech S12 phone',
                ['ram' => 12, 'storage' => 256, 'processor' => 'شام تك سريع 9', 'display' => 6.8, 'battery' => 5500, 'camera' => 108],
                [['ST-S12-256', '256GB', ['storage' => '256GB'], [], ['amal' => [3490000, 3790000, 3]]]]],
            ['qasioun-book-14', 'laptops', 'qasioun', 'حاسوب قاسيون بوك 14', 'Qasioun Book 14',
                ['ram' => 16, 'storage' => 512, 'processor' => 'قاسيون K7', 'display' => 14, 'weight' => 1.4],
                [['QB14-16-512', '16GB / 512GB', ['ram' => '16GB'], [], ['amal' => [6200000, null, 2], 'noor' => [6150000, 6500000, 1]]]]],
            ['barada-buds', 'headphones', 'barada', 'سماعات بردى اللاسلكية', 'Barada wireless headphones',
                ['battery_hours' => 30, 'noise_cancelling' => true, 'connection' => 'بلوتوث'],
                [['BRD-BUDS-BLK', 'أسود', ['color' => 'أسود'], [], ['amal' => [149000, 199000, 25], 'noor' => [155000, null, 10]]]]],
            ['yasmin-shirt', 'men', 'yasmin', 'قميص قطني رجالي ياسمين', 'Yasmin men\'s cotton shirt',
                [],
                [
                    ['YSM-SHIRT-M-WHT', 'M · أبيض', ['size' => 'M', 'color' => 'أبيض'], [], ['bayt' => [89000, null, 15]]],
                    ['YSM-SHIRT-L-WHT', 'L · أبيض', ['size' => 'L', 'color' => 'أبيض'], [], ['bayt' => [89000, null, 9]]],
                    ['YSM-SHIRT-L-BLU', 'L · أزرق', ['size' => 'L', 'color' => 'أزرق'], [], ['bayt' => [92000, null, 0]]],
                ]],
            ['qasioun-pan', 'cookware', 'qasioun', 'طقم طناجر قاسيون 10 قطع', 'Qasioun 10-piece cookware set',
                [], [['QSN-PAN-10', null, [], [], ['souq' => [499000, 560000, 5]]]]],
            ['souq-olive-oil', 'pantry', null, 'زيت زيتون بلدي 1 لتر', 'Local olive oil 1L',
                [], [['SOUQ-OIL-1L', null, [], [], ['souq' => [65000, null, 40]]]]],
        ];

        $attributes = ProductAttribute::all()->groupBy('category_id');

        foreach ($catalog as [$slug, $categorySlug, $brandSlug, $ar, $en, $specs, $variants]) {
            $category = $this->categories[$categorySlug];
            $product = Product::firstOrNew(['slug' => 'demo-'.$slug]);
            $product->fill([
                'category_id' => $category->id,
                'brand_id' => $brandSlug ? $this->brands[$brandSlug]->id : null,
                'name_ar' => $ar,
                'name_en' => $en,
                'description_ar' => self::NOTE,
                'description_en' => 'Fictional demo product for development only.',
            ]);
            // Attributed to the seller of the first store that offers it.
            $product->forceFill([
                'status' => ProductStatus::Active,
                'created_by_seller_id' => $stores[array_key_first($variants[0][4])]->seller_id,
                'published_at' => $product->published_at ?? now(),
            ])->save();
            $this->demoImages($product, $categorySlug);

            foreach ($specs as $code => $value) {
                $this->spec($product, $attributes->get($category->id), $code, $value);
            }

            foreach ($variants as $i => [$sku, $title, $options, $variantSpecs, $offers]) {
                $variant = $product->variants()->updateOrCreate(['sku' => 'DEMO-'.$sku], [
                    'title_ar' => $title,
                    'options' => $options,
                    'is_default' => $i === 0,
                    'is_active' => true,
                ]);
                // Specs that differ per variant (storage) are recorded on the
                // product for its default variant only.
                if ($i === 0) {
                    foreach ($variantSpecs as $code => $value) {
                        $this->spec($product, $attributes->get($category->id), $code, $value);
                    }
                }

                foreach ($offers as $storeKey => [$price, $was, $stock]) {
                    $store = $stores[$storeKey];
                    $offer = SellerOffer::withTrashed()->firstOrNew([
                        'store_id' => $store->id,
                        'product_variant_id' => $variant->id,
                    ]);
                    $offer->fill([
                        // Seeds give whole pounds; the database holds minor units.
                        'price_minor' => $price * 100,
                        'compare_at_price_minor' => $was ? $was * 100 : null,
                        'currency' => config('market.currency'),
                        'condition' => 'new',
                        'warranty_months' => in_array($categorySlug, ['phones', 'laptops', 'headphones'], true) ? 12 : null,
                        'handling_days' => 1,
                    ]);
                    $offer->forceFill(['status' => OfferStatus::Active, 'deleted_at' => null])->save();

                    $warehouse = Warehouse::where('store_id', $store->id)->firstOrFail();
                    InventoryItem::updateOrCreate(
                        ['seller_offer_id' => $offer->id, 'warehouse_id' => $warehouse->id],
                        ['quantity' => $stock],
                    );
                }
            }
        }
    }

    /**
     * A product proposed by النور ديجيتال and waiting for review, so the
     * moderation flow can be tried right away.
     *
     * @param  array<string, Store>  $stores
     */
    private function pendingProduct(array $stores): void
    {
        $category = $this->categories['smartwatches'];
        $product = Product::firstOrNew(['slug' => 'demo-nova-watch-2']);
        $product->fill([
            'category_id' => $category->id,
            'brand_id' => $this->brands['nova']->id,
            'name_ar' => 'ساعة نوفا الذكية 2',
            'name_en' => 'Nova Watch 2',
            'description_ar' => self::NOTE.' ينتظر مراجعة الإدارة.',
            'description_en' => 'Fictional demo product waiting for review.',
        ]);
        $product->forceFill([
            'status' => ProductStatus::PendingReview,
            'created_by_seller_id' => $stores['noor']->seller_id,
            'submitted_at' => $product->submitted_at ?? now(),
        ])->save();
        $product->variants()->updateOrCreate(['sku' => 'DEMO-NOVA-W2-BLK'], [
            'title_ar' => 'أسود',
            'options' => ['color' => 'أسود'],
            'is_default' => true,
            'is_active' => true,
        ]);
        $this->demoImages($product, 'smartwatches');
    }

    /** Two generated placeholder pictures per product (labelled DEMO), on the public bucket. */
    private function demoImages(Product $product, string $categorySlug): void
    {
        $palette = [[8, 127, 91], [16, 185, 129], [6, 78, 59], [37, 99, 235], [217, 119, 6], [190, 24, 93]];
        $color = $palette[crc32($product->slug) % count($palette)];
        $shape = match ($categorySlug) {
            'phones' => 'phone',
            'laptops' => 'laptop',
            'smartwatches' => 'watch',
            default => 'round',
        };

        foreach ([0, 1] as $i) {
            $path = "products/{$product->id}/demo-{$i}.png";
            if (! $product->images()->where('path', $path)->exists()) {
                Storage::disk('media')->put($path, self::demoPicture($product->name_en ?? $product->slug, $color, $shape, $i === 1), ['visibility' => 'public']);
                $product->images()->create([
                    'disk' => 'media',
                    'path' => $path,
                    'width' => 800,
                    'height' => 800,
                    'alt_ar' => $product->name_ar,
                    'sort_order' => $i,
                ]);
            }
        }
    }

    /** @param array{0: int, 1: int, 2: int} $rgb */
    private static function demoPicture(string $label, array $rgb, string $shape, bool $alternate): string
    {
        $size = 800;
        $img = imagecreatetruecolor($size, $size);
        imagefill($img, 0, 0, imagecolorallocate($img, 248, 250, 252));
        $main = imagecolorallocate($img, ...$rgb);
        $soft = imagecolorallocate($img, (int) (255 - (255 - $rgb[0]) * 0.18), (int) (255 - (255 - $rgb[1]) * 0.18), (int) (255 - (255 - $rgb[2]) * 0.18));
        $white = imagecolorallocate($img, 255, 255, 255);
        $dark = imagecolorallocate($img, 17, 24, 39);

        imagefilledellipse($img, 400, 360, 560, 560, $soft);
        $tilt = $alternate ? 40 : 0;
        match ($shape) {
            'phone' => [imagefilledrectangle($img, 290 + $tilt, 130, 510 + $tilt, 590, $main), imagefilledrectangle($img, 305 + $tilt, 160, 495 + $tilt, 560, $white)],
            'laptop' => [imagefilledrectangle($img, 200, 200 + $tilt, 600, 460 + $tilt, $main), imagefilledrectangle($img, 220, 220 + $tilt, 580, 440 + $tilt, $white), imagefilledrectangle($img, 150, 470 + $tilt, 650, 500 + $tilt, $main)],
            'watch' => [imagefilledrectangle($img, 350, 120, 450, 600, $main), imagefilledellipse($img, 400, 360, 230 - $tilt, 230 - $tilt, $main), imagefilledellipse($img, 400, 360, 180 - $tilt, 180 - $tilt, $white)],
            default => [imagefilledellipse($img, 400 + $tilt, 360, 300, 300, $main), imagefilledellipse($img, 400 + $tilt, 360, 140, 140, $white)],
        };

        // "DEMO · <name>" with GD's built-in font, scaled up for legibility.
        $text = mb_substr('DEMO - '.preg_replace('/[^\x20-\x7E]/', '', $label), 0, 40);
        $strip = imagecreatetruecolor(8 * strlen($text) + 8, 20);
        imagefill($strip, 0, 0, $dark);
        imagestring($strip, 4, 4, 2, $text, $white);
        imagefilledrectangle($img, 0, 680, $size, 760, $dark);
        $width = min($size - 40, imagesx($strip) * 3);
        imagecopyresampled($img, $strip, (int) (($size - $width) / 2), 690, 0, 0, $width, 60, imagesx($strip), imagesy($strip));

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function spec(Product $product, $attributes, string $code, mixed $value): void
    {
        $attribute = $attributes?->firstWhere('code', $code);
        if (! $attribute) {
            throw new RuntimeException("Demo spec [$code] isn't defined for {$product->slug}'s category.");
        }
        $product->attributeValues()->updateOrCreate(['product_attribute_id' => $attribute->id], [
            'value_text' => is_string($value) ? $value : null,
            'value_number' => is_int($value) || is_float($value) ? $value : null,
            'value_boolean' => is_bool($value) ? $value : null,
        ]);
    }
}
