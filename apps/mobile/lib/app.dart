import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

import 'core/api/api_client.dart';
import 'core/scope.dart';
import 'core/session.dart';
import 'core/shop.dart';
import 'core/theme.dart';
import 'features/shell/main_shell.dart';
import 'features/splash/splash_screen.dart';

class TeryaqMarketApp extends StatefulWidget {
  const TeryaqMarketApp({
    super.key,
    required this.api,
    this.recentSearches,
    this.splashDuration = const Duration(milliseconds: 1200),
    this.healthRefresh = const Duration(seconds: 15),
  });

  final ApiClient api;

  /// Where recent searches are kept (device storage by default).
  final RecentSearchStore? recentSearches;
  final Duration splashDuration;

  /// How often the account tab re-checks the server; null turns it off.
  final Duration? healthRefresh;

  @override
  State<TeryaqMarketApp> createState() => _TeryaqMarketAppState();
}

class _TeryaqMarketAppState extends State<TeryaqMarketApp> {
  late final SessionController _session = SessionController(widget.api);
  late final ShopController _shop = ShopController(
    api: widget.api,
    session: _session,
    recent: widget.recentSearches,
  );

  @override
  void initState() {
    super.initState();
    // Picks up a saved sign-in while the splash shows.
    _session.restore();
  }

  @override
  void dispose() {
    _shop.dispose();
    _session.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AppScope(
      api: widget.api,
      session: _session,
      shop: _shop,
      child: MaterialApp(
        title: 'ترياق ماركت',
        debugShowCheckedModeBanner: false,
        theme: buildTheme(),
        // Arabic first: the whole app lays out right-to-left.
        locale: const Locale('ar'),
        supportedLocales: const [Locale('ar'), Locale('en')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: SplashScreen(
          duration: widget.splashDuration,
          next: (_) => MainShell(healthRefresh: widget.healthRefresh),
        ),
      ),
    );
  }
}
