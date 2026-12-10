/// Catalog shapes from /api/v1/catalog (docs/api/openapi.yaml). Money comes
/// as integers in minor units (SYP has 2).
library;

class CategoryNode {
  const CategoryNode({
    required this.id,
    required this.slug,
    required this.nameAr,
    this.icon,
    this.imageUrl,
    this.children = const [],
  });

  factory CategoryNode.fromJson(Map<String, dynamic> json) => CategoryNode(
    id: json['id'] as int,
    slug: json['slug'] as String,
    nameAr: json['name_ar'] as String,
    icon: json['icon'] as String?,
    imageUrl: json['image_url'] as String?,
    children: [
      for (final c in json['children'] as List? ?? const [])
        CategoryNode.fromJson(c as Map<String, dynamic>),
    ],
  );

  final int id;
  final String slug;
  final String nameAr;

  /// A Material icon name chosen by the admin (e.g. "smartphone").
  final String? icon;
  final String? imageUrl;
  final List<CategoryNode> children;
}

class ProductSummary {
  const ProductSummary({
    required this.id,
    required this.slug,
    required this.nameAr,
    this.imageUrl,
    this.brandName,
    this.minPriceMinor,
    this.compareAtMinor,
    this.offersCount = 0,
    this.inStock = false,
  });

  factory ProductSummary.fromJson(Map<String, dynamic> json) => ProductSummary(
    id: json['id'] as int,
    slug: json['slug'] as String,
    nameAr: json['name_ar'] as String,
    imageUrl: json['image_url'] as String?,
    brandName: (json['brand'] as Map<String, dynamic>?)?['name_ar'] as String?,
    minPriceMinor: json['min_price_minor'] as int?,
    compareAtMinor: json['compare_at_price_minor'] as int?,
    offersCount: json['offers_count'] as int? ?? 0,
    inStock: json['in_stock'] as bool? ?? false,
  );

  final int id;
  final String slug;
  final String nameAr;
  final String? imageUrl;
  final String? brandName;

  /// Lowest price among offers that can be bought now; null when none.
  final int? minPriceMinor;
  final int? compareAtMinor;
  final int offersCount;
  final bool inStock;
}

class Page<T> {
  const Page(this.items, {required this.page, required this.lastPage});

  final List<T> items;
  final int page;
  final int lastPage;

  bool get hasMore => page < lastPage;
}

class StoreRef {
  const StoreRef({
    required this.id,
    required this.name,
    required this.city,
    this.returnPolicy,
  });

  factory StoreRef.fromJson(Map<String, dynamic> json) => StoreRef(
    id: json['id'] as int,
    name: json['name'] as String,
    city: json['city'] as String? ?? '',
    returnPolicy: json['return_policy'] as String?,
  );

  final int id;
  final String name;
  final String? returnPolicy;
  final String city;
}

class Offer {
  const Offer({
    required this.id,
    required this.store,
    required this.priceMinor,
    this.compareAtMinor,
    this.discountPercent,
    required this.conditionLabel,
    this.warrantyMonths,
    required this.handlingDays,
    required this.inStock,
    this.fewLeft,
  });

  factory Offer.fromJson(Map<String, dynamic> json) => Offer(
    id: json['id'] as int,
    store: StoreRef.fromJson(json['store'] as Map<String, dynamic>),
    priceMinor: json['price_minor'] as int,
    compareAtMinor: json['compare_at_price_minor'] as int?,
    discountPercent: json['discount_percent'] as int?,
    conditionLabel: json['condition_label'] as String? ?? '',
    warrantyMonths: json['warranty_months'] as int?,
    handlingDays: json['handling_days'] as int? ?? 1,
    inStock: json['in_stock'] as bool? ?? false,
    fewLeft: json['few_left'] as int?,
  );

  final int id;
  final StoreRef store;
  final int priceMinor;
  final int? compareAtMinor;
  final int? discountPercent;
  final String conditionLabel;
  final int? warrantyMonths;
  final int handlingDays;
  final bool inStock;

  /// Set when only a few units are left (e.g. 3).
  final int? fewLeft;
}

class Variant {
  const Variant({
    required this.id,
    this.titleAr,
    this.options = const {},
    this.isDefault = false,
    this.offers = const [],
  });

  factory Variant.fromJson(Map<String, dynamic> json) => Variant(
    id: json['id'] as int,
    titleAr: json['title_ar'] as String?,
    options: {
      for (final e
          in (json['options'] as Map<String, dynamic>? ?? const {}).entries)
        e.key: '${e.value}',
    },
    isDefault: json['is_default'] as bool? ?? false,
    offers: [
      for (final o in json['offers'] as List? ?? const [])
        Offer.fromJson(o as Map<String, dynamic>),
    ],
  );

  final int id;
  final String? titleAr;

  /// e.g. {"storage": "128GB", "color": "أسود"}, in the order the seller gave.
  final Map<String, String> options;
  final bool isDefault;

  /// Cheapest first.
  final List<Offer> offers;

  Offer? get bestOffer {
    for (final o in offers) {
      if (o.inStock) return o;
    }
    return null;
  }
}

class Spec {
  const Spec({required this.nameAr, required this.display});

  factory Spec.fromJson(Map<String, dynamic> json) {
    final value = json['value'];
    final unit = json['unit'] as String?;
    final text = switch (value) {
      true => 'نعم',
      false => 'لا',
      num n => n == n.roundToDouble() ? '${n.toInt()}' : '$n',
      _ => '$value',
    };
    return Spec(
      nameAr: json['name_ar'] as String,
      display: unit == null || value is bool ? text : '$text $unit',
    );
  }

  final String nameAr;
  final String display;
}

class ProductDetail {
  const ProductDetail({
    required this.id,
    required this.slug,
    required this.nameAr,
    this.descriptionAr,
    this.brandName,
    this.breadcrumb = const [],
    this.imageUrls = const [],
    this.optionNames = const [],
    this.variants = const [],
    this.specs = const [],
    this.isFavorite = false,
  });

  factory ProductDetail.fromJson(Map<String, dynamic> json) => ProductDetail(
    isFavorite: json['is_favorite'] as bool? ?? false,
    id: json['id'] as int,
    slug: json['slug'] as String,
    nameAr: json['name_ar'] as String,
    descriptionAr: json['description_ar'] as String?,
    brandName: (json['brand'] as Map<String, dynamic>?)?['name_ar'] as String?,
    breadcrumb: [
      for (final c
          in ((json['category'] as Map<String, dynamic>?)?['breadcrumb']
                  as List? ??
              const []))
        (c as Map<String, dynamic>)['name_ar'] as String,
    ],
    imageUrls: [
      for (final i in json['images'] as List? ?? const [])
        (i as Map<String, dynamic>)['url'] as String,
    ],
    optionNames: [
      for (final n in json['option_names'] as List? ?? const []) '$n',
    ],
    variants: [
      for (final v in json['variants'] as List? ?? const [])
        Variant.fromJson(v as Map<String, dynamic>),
    ],
    specs: [
      for (final s in json['specs'] as List? ?? const [])
        Spec.fromJson(s as Map<String, dynamic>),
    ],
  );

  final int id;
  final String slug;
  final String nameAr;
  final String? descriptionAr;
  final String? brandName;
  final List<String> breadcrumb;
  final List<String> imageUrls;
  final List<String> optionNames;
  final List<Variant> variants;
  final List<Spec> specs;

  /// For the signed-in customer, when the page was loaded.
  final bool isFavorite;
}

/// 189000000 minor units -> "1,890,000 ل.س" (whole pounds; Syrian prices
/// don't use piastres in practice).
String formatSyp(int minor) {
  final pounds = (minor / 100).round().toString();
  final grouped = pounds.replaceAllMapped(
    RegExp(r'\B(?=(\d{3})+(?!\d))'),
    (_) => ',',
  );
  return '$grouped ل.س';
}

/// Arabic names for common variant option keys.
String optionLabel(String key) => switch (key) {
  'color' => 'اللون',
  'storage' => 'السعة',
  'size' => 'القياس',
  'ram' => 'الذاكرة',
  _ => key,
};
