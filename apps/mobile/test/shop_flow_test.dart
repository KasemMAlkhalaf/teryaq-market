import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_market/app.dart';
import 'package:teryaq_market/core/api/api_client.dart';
import 'package:teryaq_market/core/shop.dart';
import 'package:teryaq_market/core/token_store.dart';

http.Response _json(Object body, [int status = 200]) =>
    http.Response.bytes(utf8.encode(jsonEncode(body)), status);

Map<String, dynamic> _card(String slug, String name, int price, {int? was}) => {
  'id': slug.hashCode & 0xffff,
  'slug': slug,
  'name_ar': name,
  'brand': {'slug': 'nova', 'name_ar': 'نوفا'},
  'min_price_minor': price,
  'compare_at_price_minor': was,
  'offers_count': 1,
  'in_stock': true,
};

/// A stateful stand-in for the storefront API: search, product, favorites,
/// comparison and a cart that re-prices like the real one.
class ShopBackend {
  final requests = <String>[];
  final favorites = <int>{};
  final cart = <int, int>{}; // offer id -> quantity
  final store = MemoryTokenStore();

  static final x5 = _card('nova-x5', 'هاتف نوفا X5', 189000000, was: 215000000);
  static final x3 = _card('nova-x3', 'هاتف نوفا X3', 99000000);

  ApiClient client() => ApiClient(
    baseUrl: 'http://api.test/api/v1',
    tokens: store,
    client: MockClient(_handle),
  );

  Map<String, dynamic> _product(String slug) => {
    'id': (slug == 'nova-x5' ? x5 : x3)['id'],
    'slug': slug,
    'name_ar': slug == 'nova-x5' ? 'هاتف نوفا X5' : 'هاتف نوفا X3',
    'description_ar': 'هاتف تجريبي.',
    'brand': {'name_ar': 'نوفا'},
    'category': {
      'breadcrumb': [
        {'name_ar': 'هواتف'},
      ],
    },
    'images': [],
    'option_names': [],
    'is_favorite': favorites.contains((slug == 'nova-x5' ? x5 : x3)['id']),
    'variants': [
      {
        'id': 1,
        'is_default': true,
        'options': {},
        'offers': [
          {
            'id': slug == 'nova-x5' ? 501 : 503,
            'store': {
              'id': 1,
              'name': 'متجر الأمل',
              'city': 'دمشق',
              'return_policy': 'إرجاع خلال 7 أيام',
            },
            'price_minor': slug == 'nova-x5' ? 189000000 : 99000000,
            'condition_label': 'جديد',
            'handling_days': 1,
            'in_stock': true,
            'few_left': 3,
          },
        ],
      },
    ],
    'specs': [],
  };

  Map<String, dynamic> _cartView() {
    final lines = [
      for (final e in cart.entries)
        {
          'id': e.key,
          'offer_id': e.key,
          'store_id': 1,
          'quantity': e.value,
          'unit_price_minor': e.key == 501 ? 189000000 : 99000000,
          'line_total_minor': (e.key == 501 ? 189000000 : 99000000) * e.value,
          'state': 'ok',
          'product': {
            'slug': e.key == 501 ? 'nova-x5' : 'nova-x3',
            'name_ar': e.key == 501 ? 'هاتف نوفا X5' : 'هاتف نوفا X3',
          },
        },
    ];
    final total = lines.fold<int>(
      0,
      (s, l) => s + (l['line_total_minor'] as int),
    );
    final count = cart.values.fold<int>(0, (s, q) => s + q);
    return {
      'data': {
        'groups': lines.isEmpty
            ? []
            : [
                {
                  'store': {'name': 'متجر الأمل', 'city': 'دمشق'},
                  'items': lines,
                  'subtotal_minor': total,
                },
              ],
        'totals': {
          'items_count': count,
          'subtotal_minor': total,
          'savings_minor': 0,
        },
        'has_problems': false,
        'can_checkout': lines.isNotEmpty,
      },
    };
  }

  Future<http.Response> _handle(http.Request request) async {
    final path = request.url.path.replaceFirst('/api/v1/', '');
    requests.add(
      '${request.method} $path${request.url.query.isEmpty ? '' : '?${request.url.query}'}',
    );
    final body = request.body.isEmpty
        ? <String, dynamic>{}
        : jsonDecode(request.body) as Map<String, dynamic>;

    if (path == 'auth/me') {
      return _json({
        'data': {
          'id': 1,
          'name': 'سارة',
          'phone': '+963933123456',
          'phone_verified': true,
          'roles': ['customer'],
        },
      });
    }
    if (path == 'catalog/home') {
      return _json({
        'data': {
          'banners': [
            {
              'title_ar': 'موبايلات من عدة متاجر',
              'subtitle_ar': 'قارن الأسعار',
              'category_slug': 'phones',
              'color': '#087F5B',
            },
          ],
          'categories': [
            {
              'id': 1,
              'slug': 'phones',
              'name_ar': 'هواتف',
              'icon': 'smartphone',
            },
          ],
          'daily_offers': [x5],
          'featured': [x3],
          'popular_stores': [
            {'id': 1, 'name': 'متجر الأمل', 'city': 'دمشق', 'offers_count': 5},
          ],
          'recommended': [x3],
          'popular_searches': ['نوفا'],
        },
      });
    }
    if (path == 'catalog/popular-searches') {
      return _json({
        'data': ['نوفا', 'سماعات'],
      });
    }
    if (path == 'catalog/autocomplete') {
      return _json({
        'data': {
          'products': [
            {'slug': 'nova-x5', 'name_ar': 'هاتف نوفا X5'},
          ],
          'categories': [],
          'brands': [],
        },
      });
    }
    if (path == 'catalog/search') {
      final brands = request.url.queryParametersAll['brands[]'] ?? const [];
      final data = brands.isEmpty ? [x5, x3] : [x5];
      return _json({
        'data': data,
        'meta': {
          'page': 1,
          'per_page': 20,
          'total': data.length,
          'last_page': 1,
          'engine': 'meilisearch',
          'facets': {
            'brands': [
              {'slug': 'nova', 'name_ar': 'نوفا', 'count': 2},
            ],
            'stores': [],
            'categories': [],
          },
        },
      });
    }
    if (path.startsWith('catalog/products/') && path.endsWith('/similar')) {
      return _json({
        'data': [x3],
      });
    }
    if (path.startsWith('catalog/products/')) {
      return _json({'data': _product(path.split('/').last)});
    }
    if (path == 'catalog/compare') {
      return _json({
        'data': {
          'products': [x5, x3],
          'rows': [
            {
              'key': 'price',
              'label_ar': 'السعر',
              'type': 'money',
              'group': 'general',
              'values': [189000000, 99000000],
              'best': [1],
              'differs': true,
            },
            {
              'key': 'spec.ram',
              'label_ar': 'الذاكرة',
              'unit': 'GB',
              'type': 'number',
              'group': 'specs',
              'values': [8, 4],
              'best': [0],
              'differs': true,
            },
            {
              'key': 'brand',
              'label_ar': 'العلامة التجارية',
              'type': 'text',
              'group': 'general',
              'values': ['نوفا', 'نوفا'],
              'best': [],
              'differs': false,
            },
          ],
        },
      });
    }
    if (path == 'me/favorites/ids') return _json({'data': favorites.toList()});
    if (path.startsWith('me/favorites/')) {
      final id = int.parse(path.split('/').last);
      request.method == 'PUT' ? favorites.add(id) : favorites.remove(id);
      return _json({
        'data': {'product_id': id, 'is_favorite': request.method == 'PUT'},
      });
    }
    if (path == 'cart') return _json(_cartView());
    if (path == 'cart/items') {
      final id = body['offer_id'] as int;
      cart[id] = (cart[id] ?? 0) + (body['quantity'] as int? ?? 1);
      return _json(_cartView(), 201);
    }
    if (path.startsWith('cart/items/')) {
      final id = int.parse(path.split('/').last);
      request.method == 'DELETE'
          ? cart.remove(id)
          : cart[id] = body['quantity'] as int;
      return _json(_cartView());
    }
    return _json({
      'error': {'code': 'not_found', 'message': 'غير موجود'},
    }, 404);
  }
}

Future<ShopBackend> _start(WidgetTester tester, {bool signedIn = true}) async {
  final backend = ShopBackend();
  if (signedIn) await backend.store.write('token');
  // Phone width, very tall: every home and product section gets built.
  tester.view.physicalSize = const Size(1080, 8000);
  tester.view.devicePixelRatio = 2.5;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    TeryaqMarketApp(
      api: backend.client(),
      recentSearches: MemoryRecentSearchStore(),
      splashDuration: const Duration(milliseconds: 1),
      healthRefresh: null,
    ),
  );
  await tester.pumpAndSettle();
  return backend;
}

Finder _tab(String label) =>
    find.descendant(of: find.byType(NavigationBar), matching: find.text(label));

void main() {
  testWidgets('home page sections and the bottom navigation', (tester) async {
    await _start(tester, signedIn: false);

    expect(find.text('موبايلات من عدة متاجر'), findsOneWidget);
    expect(find.text('عروض اليوم'), findsOneWidget);
    expect(find.text('وصل حديثاً'), findsOneWidget);
    expect(find.text('متاجر مميزة'), findsOneWidget);
    expect(find.text('مقترح لك'), findsOneWidget);
    for (final label in ['الرئيسية', 'الأقسام', 'السلة', 'طلباتي', 'حسابي']) {
      expect(_tab(label), findsOneWidget);
    }

    // The cart asks signed-out customers to sign in.
    await tester.tap(_tab('السلة'));
    await tester.pumpAndSettle();
    expect(find.text('سجّل دخولك لترى سلتك'), findsOneWidget);
  });

  testWidgets('search: popular searches, suggestions, results, brand filter', (
    tester,
  ) async {
    final backend = await _start(tester, signedIn: false);

    await tester.tap(find.text('ابحث عن منتج، ماركة، أو قسم'));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(ActionChip, 'سماعات'), findsOneWidget);

    await tester.enterText(find.byType(TextField), 'نوف');
    await tester.pump(const Duration(milliseconds: 300));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(ListTile, 'هاتف نوفا X5'), findsOneWidget);

    await tester.testTextInput.receiveAction(TextInputAction.search);
    await tester.pumpAndSettle();
    expect(find.text('2 نتيجة'), findsOneWidget);

    await tester.tap(find.text('فلترة'));
    await tester.pumpAndSettle();
    await tester.tap(find.widgetWithText(FilterChip, 'نوفا (2)'));
    await tester.tap(find.text('عرض النتائج'));
    await tester.pumpAndSettle();
    expect(find.text('1 نتيجة'), findsOneWidget);
    expect(backend.requests.last, contains('brands%5B%5D=nova'));
  });

  testWidgets(
    'product page: favorite, compare two products, add to cart, then the cart',
    (tester) async {
      final backend = await _start(tester);

      // From today's offers to the product page.
      await tester.tap(find.text('هاتف نوفا X5').first);
      await tester.pumpAndSettle();
      expect(find.text('الإرجاع: إرجاع خلال 7 أيام'), findsOneWidget);
      expect(find.text('منتجات مشابهة'), findsOneWidget);

      await tester.tap(find.byTooltip('أضف إلى المفضلة'));
      await tester.pumpAndSettle();
      expect(backend.favorites, isNotEmpty);
      expect(find.byTooltip('إزالة من المفضلة'), findsOneWidget);

      await tester.tap(find.text('قارن'));
      await tester.pumpAndSettle();
      expect(find.text('في المقارنة'), findsOneWidget);

      // Quantity 2, add to cart: the badge follows.
      await tester.tap(find.byTooltip('زيادة'));
      await tester.tap(find.text('أضف للسلة'));
      await tester.pumpAndSettle();
      expect(backend.cart, {501: 2});
      expect(
        find.descendant(
          of: find.byType(NavigationBar),
          matching: find.text('2'),
        ),
        findsNothing,
        reason: 'the shell is under this page',
      );

      // Second product into the comparison, then compare.
      await tester.tap(find.text('هاتف نوفا X3').first);
      await tester.pumpAndSettle();
      await tester.tap(find.text('قارن'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('قارن الآن'));
      await tester.pumpAndSettle();
      expect(find.text('الذاكرة'), findsOneWidget);
      expect(
        find.byIcon(Icons.emoji_events),
        findsNWidgets(2),
        reason: 'cheaper price and more RAM are marked',
      );
      await tester.tap(find.text('إظهار الاختلافات فقط'));
      await tester.pumpAndSettle();
      expect(find.text('العلامة التجارية'), findsNothing);

      // Back to the shell: the cart.
      Navigator.of(tester.element(find.text('المقارنة').first))
          .popUntil((r) => r.isFirst);
      await tester.pumpAndSettle();
      expect(
        find.descendant(
          of: find.byType(NavigationBar),
          matching: find.text('2'),
        ),
        findsOneWidget,
      );
      await tester.tap(_tab('السلة'));
      await tester.pumpAndSettle();
      expect(find.text('متجر الأمل · دمشق'), findsOneWidget);
      expect(find.text('المجموع (2 قطعة)'), findsOneWidget);
      expect(find.text('3,780,000 ل.س'), findsWidgets);

      await tester.tap(find.byTooltip('حذف'));
      await tester.pumpAndSettle();
      expect(find.text('سلتك فارغة'), findsOneWidget);
    },
  );
}
