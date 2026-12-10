/// Home page, search, comparison and cart shapes (docs/api/openapi.yaml).
library;

import 'catalog_models.dart';

class HomeBanner {
  const HomeBanner({
    required this.titleAr,
    required this.subtitleAr,
    required this.categorySlug,
    required this.color,
  });

  factory HomeBanner.fromJson(Map<String, dynamic> json) => HomeBanner(
    titleAr: json['title_ar'] as String,
    subtitleAr: json['subtitle_ar'] as String? ?? '',
    categorySlug: json['category_slug'] as String,
    color: int.parse(
      (json['color'] as String? ?? '#087F5B').replaceFirst('#', 'FF'),
      radix: 16,
    ),
  );

  final String titleAr;
  final String subtitleAr;
  final String categorySlug;

  /// ARGB.
  final int color;
}

class StoreCard {
  const StoreCard({
    required this.id,
    required this.name,
    required this.city,
    this.logoUrl,
    this.offersCount = 0,
  });

  factory StoreCard.fromJson(Map<String, dynamic> json) => StoreCard(
    id: json['id'] as int,
    name: json['name'] as String,
    city: json['city'] as String? ?? '',
    logoUrl: json['logo_url'] as String?,
    offersCount: json['offers_count'] as int? ?? 0,
  );

  final int id;
  final String name;
  final String city;
  final String? logoUrl;
  final int offersCount;
}

List<ProductSummary> _products(Object? list) => [
  for (final p in list as List? ?? const [])
    ProductSummary.fromJson(p as Map<String, dynamic>),
];

class HomeData {
  const HomeData({
    this.banners = const [],
    this.categories = const [],
    this.dailyOffers = const [],
    this.featured = const [],
    this.popularStores = const [],
    this.recommended = const [],
    this.popularSearches = const [],
  });

  factory HomeData.fromJson(Map<String, dynamic> json) => HomeData(
    banners: [
      for (final b in json['banners'] as List? ?? const [])
        HomeBanner.fromJson(b as Map<String, dynamic>),
    ],
    categories: [
      for (final c in json['categories'] as List? ?? const [])
        CategoryNode.fromJson(c as Map<String, dynamic>),
    ],
    dailyOffers: _products(json['daily_offers']),
    featured: _products(json['featured']),
    popularStores: [
      for (final s in json['popular_stores'] as List? ?? const [])
        StoreCard.fromJson(s as Map<String, dynamic>),
    ],
    recommended: _products(json['recommended']),
    popularSearches: [
      for (final q in json['popular_searches'] as List? ?? const []) '$q',
    ],
  );

  final List<HomeBanner> banners;
  final List<CategoryNode> categories;
  final List<ProductSummary> dailyOffers;
  final List<ProductSummary> featured;
  final List<StoreCard> popularStores;
  final List<ProductSummary> recommended;
  final List<String> popularSearches;
}

/// A filter choice with how many results it leads to.
class Facet {
  const Facet({required this.value, required this.label, required this.count});

  final String value;
  final String label;
  final int count;
}

class SearchQuery {
  const SearchQuery({
    this.q = '',
    this.category,
    this.brands = const {},
    this.stores = const {},
    this.minPrice,
    this.maxPrice,
    this.inStock = false,
    this.sort = 'relevance',
  });

  final String q;
  final String? category;
  final Set<String> brands;
  final Set<int> stores;

  /// Whole pounds (converted to minor units for the API).
  final int? minPrice;
  final int? maxPrice;
  final bool inStock;
  final String sort;

  int get activeFilters =>
      (category != null ? 1 : 0) +
      brands.length +
      stores.length +
      (minPrice != null ? 1 : 0) +
      (maxPrice != null ? 1 : 0) +
      (inStock ? 1 : 0);

  SearchQuery copyWith({
    String? q,
    String? Function()? category,
    Set<String>? brands,
    Set<int>? stores,
    int? Function()? minPrice,
    int? Function()? maxPrice,
    bool? inStock,
    String? sort,
  }) => SearchQuery(
    q: q ?? this.q,
    category: category != null ? category() : this.category,
    brands: brands ?? this.brands,
    stores: stores ?? this.stores,
    minPrice: minPrice != null ? minPrice() : this.minPrice,
    maxPrice: maxPrice != null ? maxPrice() : this.maxPrice,
    inStock: inStock ?? this.inStock,
    sort: sort ?? this.sort,
  );

  SearchQuery clearFilters() => SearchQuery(q: q, sort: sort);

  String toQueryString(int page) {
    final parts = <String>[
      if (q.isNotEmpty) 'q=${Uri.encodeQueryComponent(q)}',
      if (category case final c?) 'category=${Uri.encodeQueryComponent(c)}',
      for (final b in brands) 'brands[]=${Uri.encodeQueryComponent(b)}',
      for (final s in stores) 'stores[]=$s',
      if (minPrice case final p?) 'min_price=${p * 100}',
      if (maxPrice case final p?) 'max_price=${p * 100}',
      if (inStock) 'in_stock=1',
      'sort=$sort',
      'page=$page',
    ];
    return parts.join('&');
  }
}

class SearchResult {
  const SearchResult({
    required this.products,
    required this.total,
    required this.page,
    required this.lastPage,
    this.brands = const [],
    this.stores = const [],
    this.categories = const [],
    this.engine = 'meilisearch',
  });

  factory SearchResult.fromJson(Map<String, dynamic> json) {
    final meta = json['meta'] as Map<String, dynamic>;
    final facets = meta['facets'] is Map<String, dynamic>
        ? meta['facets'] as Map<String, dynamic>
        : const <String, dynamic>{};
    List<Facet> facetList(String key, String value, String label) => [
      for (final f in facets[key] as List? ?? const [])
        Facet(
          value: '${(f as Map<String, dynamic>)[value]}',
          label: f[label] as String,
          count: f['count'] as int? ?? 0,
        ),
    ];
    return SearchResult(
      products: _products(json['data']),
      total: meta['total'] as int? ?? 0,
      page: meta['page'] as int? ?? 1,
      lastPage: meta['last_page'] as int? ?? 1,
      brands: facetList('brands', 'slug', 'name_ar'),
      stores: facetList('stores', 'id', 'name'),
      categories: facetList('categories', 'slug', 'name_ar'),
      engine: meta['engine'] as String? ?? 'meilisearch',
    );
  }

  final List<ProductSummary> products;
  final int total;
  final int page;
  final int lastPage;
  final List<Facet> brands;
  final List<Facet> stores;
  final List<Facet> categories;
  final String engine;
}

class Suggestions {
  const Suggestions({this.products = const [], this.categories = const []});

  factory Suggestions.fromJson(Map<String, dynamic> json) => Suggestions(
    products: [
      for (final p in json['products'] as List? ?? const [])
        ((p as Map<String, dynamic>)['slug'] as String, p['name_ar'] as String),
    ],
    categories: [
      for (final c in json['categories'] as List? ?? const [])
        ((c as Map<String, dynamic>)['slug'] as String, c['name_ar'] as String),
    ],
  );

  /// (slug, name) pairs.
  final List<(String, String)> products;
  final List<(String, String)> categories;
}

class CompareRow {
  const CompareRow({
    required this.key,
    required this.label,
    this.unit,
    required this.type,
    required this.group,
    required this.values,
    this.best = const [],
    this.differs = false,
  });

  factory CompareRow.fromJson(Map<String, dynamic> json) => CompareRow(
    key: json['key'] as String,
    label: json['label_ar'] as String,
    unit: json['unit'] as String?,
    type: json['type'] as String? ?? 'text',
    group: json['group'] as String? ?? 'general',
    values: List<Object?>.from(json['values'] as List),
    best: [for (final i in json['best'] as List? ?? const []) i as int],
    differs: json['differs'] as bool? ?? false,
  );

  final String key;
  final String label;
  final String? unit;
  final String type;
  final String group;
  final List<Object?> values;

  /// Column indexes holding the best value (empty for a tie or no ranking).
  final List<int> best;
  final bool differs;

  String display(int i) {
    final v = values[i];
    return switch (v) {
      null => '—',
      true => type == 'boolean' && key == 'in_stock' ? 'متوفر' : 'نعم',
      false => key == 'in_stock' ? 'غير متوفر' : 'لا',
      int n when type == 'money' => formatSyp(n),
      num n =>
        '${n == n.roundToDouble() ? n.toInt() : n}${unit != null ? ' $unit' : ''}',
      _ => '$v',
    };
  }
}

class CompareResult {
  const CompareResult({required this.products, required this.rows});

  factory CompareResult.fromJson(Map<String, dynamic> json) => CompareResult(
    products: _products(json['products']),
    rows: [
      for (final r in json['rows'] as List)
        CompareRow.fromJson(r as Map<String, dynamic>),
    ],
  );

  final List<ProductSummary> products;
  final List<CompareRow> rows;
}

class CartLine {
  const CartLine({
    required this.id,
    required this.offerId,
    required this.quantity,
    this.unitPriceMinor,
    this.compareAtMinor,
    required this.lineTotalMinor,
    this.priceChangedFrom,
    required this.state,
    this.availableQuantity,
    this.productSlug,
    this.productName,
    this.imageUrl,
    this.variantTitle,
  });

  factory CartLine.fromJson(Map<String, dynamic> json) {
    final product = json['product'] as Map<String, dynamic>?;
    return CartLine(
      id: json['id'] as int,
      offerId: json['offer_id'] as int,
      quantity: json['quantity'] as int,
      unitPriceMinor: json['unit_price_minor'] as int?,
      compareAtMinor: json['compare_at_price_minor'] as int?,
      lineTotalMinor: json['line_total_minor'] as int? ?? 0,
      priceChangedFrom: json['price_changed_from_minor'] as int?,
      state: json['state'] as String? ?? 'ok',
      availableQuantity: json['available_quantity'] as int?,
      productSlug: product?['slug'] as String?,
      productName: product?['name_ar'] as String?,
      imageUrl: product?['image_url'] as String?,
      variantTitle:
          (json['variant'] as Map<String, dynamic>?)?['title_ar'] as String?,
    );
  }

  final int id;
  final int offerId;
  final int quantity;
  final int? unitPriceMinor;
  final int? compareAtMinor;
  final int lineTotalMinor;

  /// The price when added, if it changed since.
  final int? priceChangedFrom;

  /// ok | not_enough_stock | out_of_stock | unavailable
  final String state;
  final int? availableQuantity;
  final String? productSlug;
  final String? productName;
  final String? imageUrl;
  final String? variantTitle;

  String? get problem => switch (state) {
    'not_enough_stock' => 'المتوفر $availableQuantity فقط، عدّل الكمية',
    'out_of_stock' => 'نفدت الكمية',
    'unavailable' => 'لم يعد متاحاً',
    _ => null,
  };
}

class CartGroup {
  const CartGroup({
    required this.storeName,
    required this.storeCity,
    this.returnPolicy,
    required this.lines,
    required this.subtotalMinor,
  });

  factory CartGroup.fromJson(Map<String, dynamic> json) {
    final store = json['store'] as Map<String, dynamic>?;
    return CartGroup(
      storeName: store?['name'] as String? ?? '',
      storeCity: store?['city'] as String? ?? '',
      returnPolicy: store?['return_policy'] as String?,
      lines: [
        for (final i in json['items'] as List)
          CartLine.fromJson(i as Map<String, dynamic>),
      ],
      subtotalMinor: json['subtotal_minor'] as int? ?? 0,
    );
  }

  final String storeName;
  final String storeCity;
  final String? returnPolicy;
  final List<CartLine> lines;
  final int subtotalMinor;
}

class CartView {
  const CartView({
    this.groups = const [],
    this.itemsCount = 0,
    this.subtotalMinor = 0,
    this.savingsMinor = 0,
    this.hasProblems = false,
    this.canCheckout = false,
  });

  factory CartView.fromJson(Map<String, dynamic> json) {
    final totals = json['totals'] as Map<String, dynamic>;
    return CartView(
      groups: [
        for (final g in json['groups'] as List)
          CartGroup.fromJson(g as Map<String, dynamic>),
      ],
      itemsCount: totals['items_count'] as int? ?? 0,
      subtotalMinor: totals['subtotal_minor'] as int? ?? 0,
      savingsMinor: totals['savings_minor'] as int? ?? 0,
      hasProblems: json['has_problems'] as bool? ?? false,
      canCheckout: json['can_checkout'] as bool? ?? false,
    );
  }

  final List<CartGroup> groups;
  final int itemsCount;
  final int subtotalMinor;
  final int savingsMinor;
  final bool hasProblems;
  final bool canCheckout;

  bool get isEmpty => groups.isEmpty;
}
