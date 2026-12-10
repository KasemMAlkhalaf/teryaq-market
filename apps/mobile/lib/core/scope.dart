import 'package:flutter/material.dart';

import '../features/auth/login_screen.dart';
import 'api/api_client.dart';
import 'session.dart';
import 'shop.dart';

/// Gives every screen the API, the session and the shopping state, without
/// passing them down by hand. Sits above MaterialApp, so pushed routes see it.
class AppScope extends InheritedWidget {
  const AppScope({
    super.key,
    required this.api,
    required this.session,
    required this.shop,
    required super.child,
  });

  final ApiClient api;
  final SessionController session;
  final ShopController shop;

  static AppScope of(BuildContext context) {
    final scope = context.dependOnInheritedWidgetOfExactType<AppScope>();
    assert(scope != null, 'AppScope missing above this widget');
    return scope!;
  }

  @override
  bool updateShouldNotify(AppScope oldWidget) =>
      api != oldWidget.api ||
      session != oldWidget.session ||
      shop != oldWidget.shop;
}

/// For actions that need an account (cart, favorites): opens sign-in when
/// needed and says whether the customer is signed in afterwards.
Future<bool> ensureSignedIn(BuildContext context) async {
  final scope = AppScope.of(context);
  if (scope.session.signedIn) return true;
  ScaffoldMessenger.of(context)
      .showSnackBar(const SnackBar(content: Text('سجّل دخولك أولاً')));
  await Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) => LoginScreen(session: scope.session),
    ),
  );
  return scope.session.signedIn;
}

void showMessage(BuildContext context, String message) {
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(SnackBar(content: Text(message)));
}
