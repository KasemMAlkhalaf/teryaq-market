import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_market/app.dart';
import 'package:teryaq_market/core/api/api_client.dart';
import 'package:teryaq_market/core/api/catalog_models.dart';

http.Response _json(Object body) =>
    http.Response.bytes(utf8.encode(jsonEncode(body)), 200);

Map<String, dynamic> _offer(
  int id,
  String store,
  int price, {
  int? was,
  int? few,
  bool inStock = true,
}) => {
  'id': id,
  'store': {'id': id, 'name': store, 'city': 'دمشق'},
  'price_minor': price,
  'compare_at_price_minor': was,
  'discount_percent': was == null ? null : (100 * (1 - price / was)).round(),
  'condition_label': 'جديد',
  'warranty_months': 12,
  'handling_days': 1,
  'in_stock': inStock,
  'few_left': few,
};

final _product = {
  'id': 1,
  'slug': 'nova-x5',
  'name_ar': 'هاتف نوفا X5',
  'description_ar': 'هاتف تجريبي.',
  'brand': {'name_ar': 'نوفا'},
  'category': {
    'breadcrumb': [
      {'name_ar': 'إلكترونيات'},
      {'name_ar': 'هواتف'},
    ],
  },
  'images': [],
  'option_names': ['storage', 'color'],
  'variants': [
    {
      'id': 10,
      'title_ar': '128GB · أسود',
      'options': {'storage': '128GB', 'color': 'أسود'},
      'is_default': true,
      'offers': [
        _offer(1, 'النور ديجيتال', 189000000, few: 4),
        _offer(2, 'متجر الأمل', 195000000, was: 215000000),
      ],
    },
    {
      'id': 11,
      'title_ar': '256GB · أزرق',
      'options': {'storage': '256GB', 'color': 'أزرق'},
      'is_default': false,
      'offers': [_offer(3, 'متجر الأمل', 225000000)],
    },
  ],
  'specs': [
    {'name_ar': 'الذاكرة العشوائية', 'unit': 'GB', 'value': 8},
    {'name_ar': 'NFC', 'unit': null, 'value': true},
  ],
};

ApiClient _api() => ApiClient(
  baseUrl: 'http://api.test/api/v1',
  client: MockClient((request) async {
    final path = request.url.path.replaceFirst('/api/v1/', '');
    return switch (path) {
      'catalog/categories' => _json({
        'data': [
          {
            'id': 1,
            'slug': 'electronics',
            'name_ar': 'إلكترونيات',
            'icon': 'devices',
            'children': [
              {
                'id': 2,
                'slug': 'phones',
                'name_ar': 'هواتف محمولة',
                'icon': 'smartphone',
                'children': [],
              },
            ],
          },
        ],
      }),
      'catalog/products' => _json({
        'data': [
          {
            'id': 1,
            'slug': 'nova-x5',
            'name_ar': 'هاتف نوفا X5',
            'brand': {'name_ar': 'نوفا'},
            'min_price_minor': 189000000,
            'offers_count': 2,
            'in_stock': true,
          },
          {
            'id': 2,
            'slug': 'gone',
            'name_ar': 'منتج نفد',
            'min_price_minor': null,
            'offers_count': 0,
            'in_stock': false,
          },
        ],
        'meta': {'page': 1, 'per_page': 20, 'total': 2, 'last_page': 1},
      }),
      'catalog/products/nova-x5' => _json({'data': _product}),
      _ => _json({
        'data': {'status': 'ok', 'checks': {}},
      }),
    };
  }),
);

void main() {
  test('prices are shown in whole Syrian pounds with separators', () {
    expect(formatSyp(189000000), '1,890,000 ل.س');
    expect(formatSyp(6500000), '65,000 ل.س');
  });

  testWidgets(
    'browse: categories, a category\'s products, a product with offers and variants',
    (tester) async {
      tester.view.physicalSize = const Size(1080, 2400);
      tester.view.devicePixelRatio = 2.5;
      addTearDown(tester.view.reset);

      await tester.pumpWidget(
        TeryaqMarketApp(
          api: _api(),
          splashDuration: const Duration(milliseconds: 1),
          healthRefresh: null,
        ),
      );
      await tester.pumpAndSettle();

      await tester.tap(
        find.descendant(
          of: find.byType(NavigationBar),
          matching: find.text('الأقسام'),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text('إلكترونيات').last);
      await tester.pumpAndSettle();

      // Sub-category chips and product cards with the lowest price.
      expect(find.widgetWithText(ActionChip, 'هواتف محمولة'), findsOneWidget);
      expect(find.text('1,890,000 ل.س'), findsOneWidget);
      expect(find.text('من 2 متاجر'), findsOneWidget);
      expect(find.text('غير متوفر حالياً'), findsOneWidget);

      await tester.tap(find.text('هاتف نوفا X5'));
      await tester.pumpAndSettle();

      // Cheapest offer first and marked; struck-through old price and discount on the other.
      expect(find.text('إلكترونيات ‹ هواتف'), findsOneWidget);
      expect(find.text('العروض من المتاجر (2)'), findsOneWidget);
      expect(find.text('أفضل سعر'), findsOneWidget);
      expect(find.text('بقي 4 فقط'), findsOneWidget);
      expect(find.text('خصم 9٪'), findsOneWidget);
      expect(find.text('8 GB'), findsOneWidget);
      expect(find.text('نعم'), findsOneWidget);

      // Picking another storage switches to that variant's offers.
      await tester.tap(find.widgetWithText(ChoiceChip, '256GB'));
      await tester.pumpAndSettle();
      expect(find.text('العروض من المتاجر (1)'), findsOneWidget);
      expect(find.text('السعة: 256GB'), findsOneWidget);
      expect(find.text('اللون: أزرق'), findsOneWidget);
    },
  );
}
