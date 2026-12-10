import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:teryaq_market/app.dart';

import 'fake_backend.dart';

/// The account card, sign-in and server status live under the "حسابي" tab.
Future<void> openAccountTab(WidgetTester tester) async {
  await tester.tap(
    find.descendant(
      of: find.byType(NavigationBar),
      matching: find.text('حسابي'),
    ),
  );
  await tester.pumpAndSettle();
}

Future<FakeBackend> _start(
  WidgetTester tester, {
  void Function(FakeBackend)? setUp,
}) async {
  final backend = FakeBackend();
  setUp?.call(backend);
  // Tall enough that the whole home screen is laid out.
  tester.view.physicalSize = const Size(1080, 2400);
  tester.view.devicePixelRatio = 2.5;
  addTearDown(tester.view.reset);
  await tester.pumpWidget(
    TeryaqMarketApp(
      api: backend.client(),
      splashDuration: const Duration(milliseconds: 1),
      healthRefresh: null,
    ),
  );
  await tester.pumpAndSettle();
  await openAccountTab(tester);
  return backend;
}

Future<void> _type(WidgetTester tester, String label, String value) async {
  await tester.enterText(find.widgetWithText(TextField, label), value);
}

void main() {
  testWidgets(
    'login: a wrong password shows the server message, the right one signs in',
    (tester) async {
      await _start(
        tester,
        setUp: (b) => b.addUser('+963933123456', 'سارة', 'secret123'),
      );

      await tester.tap(find.text('تسجيل الدخول'));
      await tester.pumpAndSettle();
      await _type(tester, 'رقم الموبايل', '0933 123 456');
      await _type(tester, 'كلمة المرور', 'wrong1234');
      await tester.tap(find.widgetWithText(FilledButton, 'دخول'));
      await tester.pumpAndSettle();

      expect(find.text('رقم الهاتف أو كلمة المرور غير صحيحة.'), findsOneWidget);

      await _type(tester, 'كلمة المرور', 'secret123');
      await tester.tap(find.widgetWithText(FilledButton, 'دخول'));
      await tester.pumpAndSettle();

      expect(find.text('أهلاً سارة'), findsOneWidget);
      expect(find.text('رقمك غير مؤكَّد بعد.'), findsNothing);
    },
  );

  testWidgets(
    'register shows field errors, then confirms the number by SMS code',
    (tester) async {
      final backend = await _start(
        tester,
        setUp: (b) => b.addUser('+963933123456', 'سارة', 'secret123'),
      );

      await tester.tap(find.text('حساب جديد'));
      await tester.pumpAndSettle();
      await _type(tester, 'الاسم', 'خالد');
      await _type(tester, 'رقم الموبايل', '0933123456');
      await _type(tester, 'كلمة المرور', 'secret123');
      await tester.tap(find.widgetWithText(FilledButton, 'إنشاء الحساب'));
      await tester.pumpAndSettle();

      // A field error goes under its field, not in a banner.
      expect(find.text('هذا الرقم مسجّل مسبقاً.'), findsOneWidget);
      expect(find.text('البيانات المدخلة غير صحيحة.'), findsNothing);

      await _type(tester, 'رقم الموبايل', '0944555666');
      await tester.tap(find.widgetWithText(FilledButton, 'إنشاء الحساب'));
      await tester.pumpAndSettle();

      // The verification screen sent a code right away.
      expect(find.text('تأكيد رقم الموبايل'), findsOneWidget);
      expect(find.textContaining('0944 555 666'), findsOneWidget);
      expect(backend.requests, contains('POST auth/phone/send-code'));
      expect(
        find.text('وضع التطوير (بدون مزوّد رسائل): الرمز هو 482913'),
        findsOneWidget,
      );
      expect(find.text('إعادة الإرسال بعد 60 ثانية'), findsOneWidget);

      await _type(tester, 'رمز التحقق', '111111');
      await tester.pumpAndSettle();
      expect(find.text('الرمز غير صحيح أو انتهت صلاحيته.'), findsOneWidget);

      // Six digits submit on their own; Arabic-Indic digits are accepted by the field.
      await _type(tester, 'رمز التحقق', '482913');
      await tester.pumpAndSettle();

      expect(find.text('أهلاً خالد'), findsOneWidget);
      expect(find.text('رقمك غير مؤكَّد بعد.'), findsNothing);
      expect(backend.users['+963944555666']!['phone_verified'], isTrue);
    },
  );

  testWidgets(
    'forgot password: number, then code and new password, ends signed in',
    (tester) async {
      final backend = await _start(
        tester,
        setUp: (b) => b.addUser('+963933123456', 'سارة', 'oldpass123'),
      );

      await tester.tap(find.text('تسجيل الدخول'));
      await tester.pumpAndSettle();
      await _type(tester, 'رقم الموبايل', '0933123456');
      await tester.tap(find.text('نسيت كلمة المرور؟'));
      await tester.pumpAndSettle();

      // The number carries over from the login screen.
      expect(find.text('0933123456'), findsOneWidget);
      await tester.tap(find.widgetWithText(FilledButton, 'إرسال الرمز'));
      await tester.pumpAndSettle();
      expect(
        find.text('إذا كان الرقم مسجّلاً فسيصله رمز لاستعادة كلمة المرور.'),
        findsOneWidget,
      );

      await _type(tester, 'رمز التحقق', '482913');
      await _type(tester, 'كلمة المرور الجديدة', 'newpass123');
      await tester.tap(find.widgetWithText(FilledButton, 'تغيير كلمة المرور'));
      await tester.pumpAndSettle();

      expect(find.text('أهلاً سارة'), findsOneWidget);
      expect(backend.users['+963933123456']!['password'], 'newpass123');
    },
  );

  testWidgets('a saved sign-in is restored; an expired one is dropped', (
    tester,
  ) async {
    final backend = FakeBackend()..addUser('+963933123456', 'سارة', 'x1234567');
    backend.tokens['saved'] = '+963933123456';
    await backend.store.write('saved');

    await tester.pumpWidget(
      TeryaqMarketApp(
        api: backend.client(),
        splashDuration: const Duration(milliseconds: 1),
        healthRefresh: null,
      ),
    );
    await tester.pumpAndSettle();
    await openAccountTab(tester);
    expect(find.text('أهلاً سارة'), findsOneWidget);

    // Same app, token revoked on the server meanwhile.
    final expired = FakeBackend();
    await expired.store.write('revoked');
    await tester.pumpWidget(const SizedBox());
    await tester.pumpWidget(
      TeryaqMarketApp(
        api: expired.client(),
        splashDuration: const Duration(milliseconds: 1),
        healthRefresh: null,
      ),
    );
    await tester.pumpAndSettle();
    await openAccountTab(tester);
    expect(find.text('تسجيل الدخول'), findsOneWidget);
    expect(await expired.store.read(), isNull);
  });

  testWidgets('account: rename and sign out', (tester) async {
    final backend = await _start(
      tester,
      setUp: (b) => b.addUser('+963933123456', 'سارة', 'secret123'),
    );
    await tester.tap(find.text('تسجيل الدخول'));
    await tester.pumpAndSettle();
    await _type(tester, 'رقم الموبايل', '0933123456');
    await _type(tester, 'كلمة المرور', 'secret123');
    await tester.tap(find.widgetWithText(FilledButton, 'دخول'));
    await tester.pumpAndSettle();

    await tester.tap(find.text('الملف الشخصي'));
    await tester.pumpAndSettle();
    expect(find.text('0933 123 456'), findsOneWidget);
    expect(find.text('مؤكَّد'), findsOneWidget);

    await tester.tap(find.byTooltip('تعديل الاسم'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).last, 'سارة أحمد');
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(find.text('سارة أحمد'), findsOneWidget);

    await tester.tap(find.text('تسجيل الخروج'));
    await tester.pumpAndSettle();
    expect(find.text('أهلاً سارة أحمد'), findsNothing);
    expect(find.text('تسجيل الدخول'), findsOneWidget);
    expect(backend.requests, contains('POST auth/logout'));
    expect(await backend.store.read(), isNull);
  });
}
