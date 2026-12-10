import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_market/app.dart';
import 'package:teryaq_market/core/api/api_client.dart';

import 'auth_flow_test.dart' show openAccountTab;

ApiClient _api(Future<http.Response> Function() respond) => ApiClient(
  baseUrl: 'http://api.test/api/v1',
  client: MockClient((_) => respond()),
);

Future<http.Response> _healthy() async => http.Response.bytes(
  utf8.encode(
    jsonEncode({
      'data': {
        'status': 'ok',
        'checks': {
          'database': {'status': 'up', 'ms': 2},
          'redis': {'status': 'up', 'ms': 1},
          'search': {'status': 'up', 'ms': 5},
          'storage': {'status': 'up', 'ms': 9},
        },
      },
    }),
  ),
  200,
);

void main() {
  testWidgets('splash, then the home screen shows the live server status', (
    tester,
  ) async {
    await tester.pumpWidget(
      TeryaqMarketApp(
        api: _api(_healthy),
        splashDuration: const Duration(milliseconds: 300),
        healthRefresh: null,
      ),
    );

    // Splash: names and a loader.
    expect(find.text('ترياق ماركت'), findsOneWidget);
    expect(find.text('TERYAQ MARKET'), findsOneWidget);
    expect(find.byType(CircularProgressIndicator), findsOneWidget);

    await tester.pump(const Duration(milliseconds: 300));
    await tester.pumpAndSettle();
    await openAccountTab(tester);

    expect(find.text('كل الخدمات تعمل'), findsOneWidget);
    expect(find.text('قاعدة البيانات'), findsOneWidget);
    expect(find.text('يعمل'), findsNWidgets(4));
  });

  testWidgets('the app is Arabic and right-to-left', (tester) async {
    await tester.pumpWidget(
      TeryaqMarketApp(
        api: _api(_healthy),
        splashDuration: const Duration(milliseconds: 1),
        healthRefresh: null,
      ),
    );
    await tester.pumpAndSettle();
    await openAccountTab(tester);

    final context = tester.element(find.text('حالة الخادم'));
    expect(Directionality.of(context), TextDirection.rtl);
    expect(Localizations.localeOf(context).languageCode, 'ar');
  });

  testWidgets(
    'an unreachable server shows the reason, and the refresh button retries',
    (tester) async {
      var calls = 0;
      await tester.pumpWidget(
        TeryaqMarketApp(
          api: _api(() async {
            calls++;
            // Offline for the home page (1st call) and the status check (2nd).
            if (calls <= 2) throw http.ClientException('offline');
            return _healthy();
          }),
          splashDuration: const Duration(milliseconds: 1),
          healthRefresh: null,
        ),
      );
      await tester.pumpAndSettle();
      await openAccountTab(tester);

      expect(
        find.text('تعذّر الاتصال بالخادم. تحقق من الإنترنت.'),
        findsOneWidget,
      );

      await tester.tap(find.byTooltip('إعادة الفحص'));
      await tester.pumpAndSettle();

      expect(find.text('كل الخدمات تعمل'), findsOneWidget);
    },
  );
}
