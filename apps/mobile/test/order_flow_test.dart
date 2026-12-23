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

/// Cart → address → checkout → order → cancel, against an in-memory API
/// that behaves like the real one (idempotency included).
class OrderBackend {
  final store = MemoryTokenStore();
  final addresses = <Map<String, dynamic>>[];
  final placeCalls = <Map<String, Object?>>[];
  final orders = <String, Map<String, dynamic>>{};
  bool cartFull = true;

  /// The server offers Teryaq Pay too (Teryaq Bank connected).
  bool bankPay = false;

  ApiClient client() => ApiClient(
    baseUrl: 'http://api.test/api/v1',
    tokens: store,
    client: MockClient(_handle),
  );

  Map<String, dynamic> get _cart => {
    'data': {
      'groups': cartFull
          ? [
              {
                'store': {'name': 'متجر الأمل', 'city': 'دمشق'},
                'items': [
                  {
                    'id': 1,
                    'offer_id': 501,
                    'quantity': 1,
                    'unit_price_minor': 20000000,
                    'line_total_minor': 20000000,
                    'state': 'ok',
                    'product': {'slug': 'x5', 'name_ar': 'هاتف نوفا X5'},
                  },
                ],
                'subtotal_minor': 20000000,
              },
            ]
          : [],
      'totals': {
        'items_count': cartFull ? 1 : 0,
        'subtotal_minor': cartFull ? 20000000 : 0,
        'savings_minor': 0,
      },
      'has_problems': false,
      'can_checkout': cartFull,
    },
  };

  Map<String, dynamic> _preview(Uri url) {
    final coupon = url.queryParameters['coupon_code'];
    final valid = coupon?.toUpperCase() == 'DEMO10';
    final discount = valid ? 2000000 : 0;
    final address = addresses.isEmpty ? null : addresses.first;
    return {
      'data': {
        'address': address,
        'groups': [
          {
            'store': {'name': 'متجر الأمل', 'city': 'دمشق'},
            'items': [
              {
                'name_ar': 'هاتف نوفا X5',
                'unit_price_minor': 20000000,
                'quantity': 1,
              },
            ],
            'subtotal_minor': 20000000,
            'shipping_minor': 1000000,
            'discount_minor': discount,
            'total_minor': 21000000 - discount,
            'estimated_delivery_date': '2026-11-18',
          },
        ],
        'totals': {
          'subtotal_minor': 20000000,
          'discount_minor': discount,
          'shipping_minor': 1000000,
          'total_minor': 21000000 - discount,
        },
        'coupon': valid ? {'code': 'DEMO10'} : null,
        'coupon_error': coupon != null && !valid ? 'كود الخصم غير صحيح.' : null,
        'problems': [],
        'payment_methods': [
          {'method': 'cod', 'label': 'الدفع نقداً عند الاستلام'},
          if (bankPay)
            {'method': 'teryaq_pay', 'label': 'الدفع بمحفظة ترياق بنك'},
        ],
        'can_place': address != null && (coupon == null || valid),
      },
    };
  }

  Map<String, dynamic> _order(String number, String status) => {
    'number': number,
    'status': status,
    'status_label': status == 'cancelled' ? 'ملغى' : 'تم الطلب',
    'placed_at': '2026-11-16T10:00:00+00:00',
    'total_minor': 19000000,
    'items_count': 1,
    'stores_count': 1,
    'address': addresses.first,
    'payment_status_label': 'بانتظار الدفع عند الاستلام',
    'coupon_code': 'DEMO10',
    'totals': {
      'subtotal_minor': 20000000,
      'discount_minor': 2000000,
      'shipping_minor': 1000000,
      'total_minor': 19000000,
    },
    'seller_orders': [
      {
        'number': '$number-1',
        'store': {'name': 'متجر الأمل'},
        'status': status == 'cancelled' ? 'cancelled' : 'pending',
        'status_label': status == 'cancelled' ? 'ملغى' : 'بانتظار تأكيد المتجر',
        'step': status == 'cancelled' ? -1 : 0,
        'estimated_delivery_date': '2026-11-18',
        'cancel_reason': status == 'cancelled' ? 'ألغاه الزبون' : null,
        'items': [
          {
            'name_ar': 'هاتف نوفا X5',
            'unit_price_minor': 20000000,
            'quantity': 1,
            'cancelled_quantity': 0,
          },
        ],
        'total_minor': 20000000,
        'history': [
          {
            'status_label': 'بانتظار تأكيد المتجر',
            'at': '2026-11-16T10:00:00+00:00',
          },
        ],
      },
    ],
    'can_cancel': status != 'cancelled',
    'can_confirm_receipt': false,
  };

  Future<http.Response> _handle(http.Request request) async {
    final path = request.url.path.replaceFirst('/api/v1/', '');
    final body = request.body.isEmpty
        ? <String, dynamic>{}
        : jsonDecode(request.body) as Map<String, dynamic>;
    switch ('${request.method} $path') {
      case 'GET auth/me':
        return _json({
          'data': {
            'id': 1,
            'name': 'سارة',
            'phone': '+963933123456',
            'phone_verified': true,
            'roles': ['customer'],
          },
        });
      case 'GET cart':
        return _json(_cart);
      case 'GET me/favorites/ids':
        return _json({'data': []});
      case 'GET me/addresses':
        return _json({'data': addresses});
      case 'POST me/addresses':
        final a = {
          'id': addresses.length + 1,
          ...body,
          'is_default': true,
          'one_line': '${body['city']}، ${body['area']}',
        };
        addresses.insert(0, a);
        return _json({'data': a}, 201);
      case 'GET checkout':
        return _json(_preview(request.url));
      case 'POST checkout':
        placeCalls.add({...body, 'key': request.headers['Idempotency-Key']});
        final number = 'TM-261116-ABCDEF';
        final created = !orders.containsKey(number);
        orders[number] = _order(number, 'placed');
        if (body['payment_method'] == 'teryaq_pay') {
          orders[number]!['payment_status_label'] =
              'بانتظار الدفع من ترياق بنك';
          orders[number]!['payment_action'] = {
            'type': 'teryaq_pay',
            'payment_id': 'pi_test',
            'qr_payload': 'teryaqpay://pay/pi_test',
            'amount_minor': 21000000,
            'expires_at': '2026-11-16T10:30:00+00:00',
          };
        }
        cartFull = false;
        return _json({
          'data': orders[number],
          'meta': {'created': created},
        }, created ? 201 : 200);
      case 'GET orders':
        return _json({
          'data': orders.values.toList(),
          'meta': {'page': 1, 'last_page': 1, 'total': orders.length},
        });
    }
    if (path.startsWith('orders/') && path.endsWith('/cancel')) {
      final number = path.split('/')[1];
      orders[number] = _order(number, 'cancelled');
      return _json({'data': orders[number]});
    }
    if (path.startsWith('orders/')) {
      return _json({'data': orders[path.split('/')[1]]});
    }
    return _json({
      'error': {'code': 'not_found', 'message': 'غير موجود'},
    }, 404);
  }
}

Finder _tab(String label) =>
    find.descendant(of: find.byType(NavigationBar), matching: find.text(label));

void main() {
  testWidgets(
    'from the cart to a placed order, then tracking and cancelling it',
    (tester) async {
      final backend = OrderBackend();
      await backend.store.write('token');
      tester.view.physicalSize = const Size(1080, 6000);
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

      await tester.tap(_tab('السلة'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('إتمام الطلب'));
      await tester.pumpAndSettle();

      // No address yet: confirm is disabled until one is added.
      expect(
        tester
            .widget<FilledButton>(
              find.widgetWithText(FilledButton, 'تأكيد الطلب · 210,000 ل.س'),
            )
            .onPressed,
        isNull,
      );
      await tester.tap(find.text('أضف عنوان التوصيل'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('عنوان جديد'));
      await tester.pumpAndSettle();
      expect(
        find.text('سارة'),
        findsOneWidget,
        reason: 'the recipient defaults to the customer',
      );
      await tester.enterText(find.widgetWithText(TextField, 'المدينة'), 'دمشق');
      await tester.enterText(
        find.widgetWithText(TextField, 'المنطقة'),
        'المزة',
      );
      await tester.tap(find.text('حفظ العنوان'));
      await tester.pumpAndSettle();

      // Back on checkout with the new address, delivery per store and an ETA.
      expect(find.text('دمشق، المزة\nسارة · 0933 123 456'), findsOneWidget);
      expect(find.textContaining('يصل حوالي 18/11/2026'), findsOneWidget);
      expect(find.text('الدفع نقداً عند الاستلام'), findsOneWidget);

      await tester.enterText(find.byType(TextField).first, 'nope');
      await tester.tap(find.text('تطبيق'));
      await tester.pumpAndSettle();
      expect(find.text('كود الخصم غير صحيح.'), findsOneWidget);
      await tester.enterText(find.byType(TextField).first, 'demo10');
      await tester.tap(find.text('تطبيق'));
      await tester.pumpAndSettle();
      expect(find.text('تم تطبيق DEMO10: وفّرت 20,000 ل.س'), findsOneWidget);

      await tester.tap(find.text('تأكيد الطلب · 190,000 ل.س'));
      await tester.pumpAndSettle();

      expect(backend.placeCalls, hasLength(1));
      expect(backend.placeCalls.single['key'], startsWith('app-'));
      expect(backend.placeCalls.single['expected_total_minor'], 19000000);
      expect(backend.placeCalls.single['coupon_code'], 'demo10');
      expect(find.text('تم استلام طلبك'), findsOneWidget);
      expect(find.text('TM-261116-ABCDEF'), findsOneWidget);
      expect(
        find.text('قيد التجهيز'),
        findsOneWidget,
        reason: 'the 4-step tracker',
      );
      expect(find.text('الوصول المتوقع: 18/11/2026'), findsOneWidget);

      // Cancel from the order page.
      await tester.tap(find.text('إلغاء الطلب'));
      await tester.pumpAndSettle();
      await tester.tap(find.widgetWithText(FilledButton, 'إلغاء الطلب'));
      await tester.pumpAndSettle();
      expect(find.text('أُلغي: ألغاه الزبون'), findsOneWidget);
      expect(find.text('إلغاء الطلب'), findsNothing);

      // And it's in "my orders".
      Navigator.of(tester.element(find.text('TM-261116-ABCDEF')))
          .popUntil((r) => r.isFirst);
      await tester.pumpAndSettle();
      await tester.tap(_tab('طلباتي'));
      await tester.pumpAndSettle();
      expect(find.text('TM-261116-ABCDEF'), findsOneWidget);
      expect(find.text('ملغى'), findsOneWidget);
    },
  );

  testWidgets(
    'paying with Teryaq Bank: the order shows how to open the bank app',
    (tester) async {
      final backend = OrderBackend()..bankPay = true;
      backend.addresses.add({
        'id': 1,
        'recipient_name': 'سارة',
        'phone': '+963933123456',
        'city': 'دمشق',
        'area': 'المزة',
        'is_default': true,
        'one_line': 'دمشق، المزة',
      });
      await backend.store.write('token');
      tester.view.physicalSize = const Size(1080, 6000);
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
      await tester.tap(_tab('السلة'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('إتمام الطلب'));
      await tester.pumpAndSettle();

      await tester.tap(find.text('الدفع بمحفظة ترياق بنك'));
      await tester.pumpAndSettle();
      await tester.tap(find.textContaining('تأكيد الطلب'));
      await tester.pumpAndSettle();

      expect(backend.placeCalls.single['payment_method'], 'teryaq_pay');
      expect(find.byKey(const ValueKey('teryaq-pay')), findsOneWidget);
      expect(find.text('افتح ترياق بنك للدفع'), findsOneWidget);
      expect(
        find.text('بتاريخ 16/11/2026 · بانتظار الدفع من ترياق بنك'),
        findsOneWidget,
      );
    },
  );
}
