import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../auth/login_screen.dart';
import '../auth/register_screen.dart';
import '../auth/verify_phone_screen.dart';
import '../compare/compare_screen.dart';
import '../addresses/addresses_screen.dart';
import '../favorites/favorites_screen.dart';
import 'account_screen.dart';

const _serviceLabels = {
  'database': 'قاعدة البيانات',
  'redis': 'Redis',
  'search': 'البحث',
  'storage': 'التخزين',
};

/// Spec screen 12 (so far): sign in or the profile, favorites, comparison,
/// and the server status (useful while the platform is being built).
class AccountTab extends StatelessWidget {
  const AccountTab({super.key, this.healthRefresh});

  final Duration? healthRefresh;

  void _push(BuildContext context, Widget screen) =>
      Navigator.of(context)
          .push(MaterialPageRoute<void>(builder: (_) => screen));

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('حسابي')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          ListenableBuilder(
            listenable: scope.session,
            builder: (context, _) =>
                _AccountCard(onOpen: (screen) => _push(context, screen)),
          ),
          const SizedBox(height: 16),
          ListenableBuilder(
            listenable: scope.shop,
            builder: (context, _) => Card(
              child: Column(
                children: [
                  ListTile(
                    leading: const Icon(
                      Icons.favorite_border,
                      color: BrandColors.primary,
                    ),
                    title: const Text('المفضلة'),
                    trailing: scope.shop.favorites.isEmpty
                        ? null
                        : Text('${scope.shop.favorites.length}'),
                    onTap: () async {
                      if (await ensureSignedIn(context) && context.mounted) {
                        _push(context, const FavoritesScreen());
                      }
                    },
                  ),
                  const Divider(height: 1),
                  ListTile(
                    leading: const Icon(
                      Icons.compare_arrows,
                      color: BrandColors.primary,
                    ),
                    title: const Text('المقارنة'),
                    trailing: scope.shop.compare.isEmpty
                        ? null
                        : Text('${scope.shop.compare.length}'),
                    onTap: () => _push(context, const CompareScreen()),
                  ),
                  const Divider(height: 1),
                  ListTile(
                    leading: const Icon(
                      Icons.location_on_outlined,
                      color: BrandColors.primary,
                    ),
                    title: const Text('عناويني'),
                    onTap: () async {
                      if (await ensureSignedIn(context) && context.mounted) {
                        _push(context, const AddressesScreen());
                      }
                    },
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 16),
          _ServerStatus(api: scope.api, refreshEvery: healthRefresh),
          const SizedBox(height: 12),
          const Text(
            'المرحلة 5: إتمام الطلب والطلبات. لوحات البائع والإدارة بالمرحلة 6.',
            textAlign: TextAlign.center,
            style: TextStyle(fontSize: 12, color: BrandColors.textMuted),
          ),
        ],
      ),
    );
  }
}

class _AccountCard extends StatelessWidget {
  const _AccountCard({required this.onOpen});

  final void Function(Widget screen) onOpen;

  @override
  Widget build(BuildContext context) {
    final session = AppScope.of(context).session;
    final text = Theme.of(context).textTheme;
    final user = session.user;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: user == null
            ? Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    'حسابك',
                    style: text.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    'سجّل دخولك لتحفظ المفضلة وتملأ سلتك وتتابع طلباتك.',
                    style: text.bodyMedium?.copyWith(
                      color: BrandColors.textMuted,
                    ),
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: FilledButton(
                          onPressed: () =>
                              onOpen(LoginScreen(session: session)),
                          child: const Text('تسجيل الدخول'),
                        ),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: OutlinedButton(
                          onPressed: () =>
                              onOpen(RegisterScreen(session: session)),
                          child: const Text('حساب جديد'),
                        ),
                      ),
                    ],
                  ),
                ],
              )
            : Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      const CircleAvatar(
                        backgroundColor: BrandColors.background,
                        child: Icon(Icons.person, color: BrandColors.primary),
                      ),
                      const SizedBox(width: 12),
                      Expanded(
                        child: Text(
                          'أهلاً ${user.name}',
                          style: text.titleMedium?.copyWith(
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                      TextButton(
                        onPressed: () =>
                            onOpen(AccountScreen(session: session)),
                        child: const Text('الملف الشخصي'),
                      ),
                    ],
                  ),
                  if (!user.phoneVerified) ...[
                    const SizedBox(height: 12),
                    Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: const Color(0xFFFFFBEB),
                        borderRadius: BorderRadius.circular(12),
                      ),
                      child: Row(
                        children: [
                          const Expanded(child: Text('رقمك غير مؤكَّد بعد.')),
                          TextButton(
                            onPressed: () =>
                                onOpen(VerifyPhoneScreen(session: session)),
                            child: const Text('أكّد الآن'),
                          ),
                        ],
                      ),
                    ),
                  ],
                ],
              ),
      ),
    );
  }
}

class _ServerStatus extends StatefulWidget {
  const _ServerStatus({required this.api, this.refreshEvery});

  final ApiClient api;
  final Duration? refreshEvery;

  @override
  State<_ServerStatus> createState() => _ServerStatusState();
}

class _ServerStatusState extends State<_ServerStatus> {
  Health? _health;
  String? _error;
  bool _loading = true;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _check();
    if (widget.refreshEvery case final every?) {
      _timer = Timer.periodic(every, (_) => _check());
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  Future<void> _check() async {
    try {
      final health = await widget.api.health();
      if (!mounted) return;
      setState(() {
        _health = health;
        _error = null;
        _loading = false;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _health = null;
        _error = e.message;
        _loading = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final health = _health;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    'حالة الخادم',
                    style: text.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                IconButton(
                  tooltip: 'إعادة الفحص',
                  icon: const Icon(Icons.refresh),
                  onPressed: _check,
                ),
              ],
            ),
            Text(
              widget.api.baseUrl,
              textDirection: TextDirection.ltr,
              textAlign: TextAlign.end,
              style: text.bodySmall?.copyWith(color: BrandColors.textMuted),
            ),
            const SizedBox(height: 8),
            if (_loading)
              const Center(
                child: CircularProgressIndicator(color: BrandColors.primary),
              )
            else if (health == null)
              Text(
                _error ?? 'تعذّر الفحص.',
                style: const TextStyle(color: BrandColors.danger),
              )
            else ...[
              Text(
                health.ok ? 'كل الخدمات تعمل' : 'بعض الخدمات متوقفة',
                style: text.titleSmall?.copyWith(
                  fontWeight: FontWeight.w700,
                  color: health.ok ? BrandColors.primary : BrandColors.danger,
                ),
              ),
              for (final MapEntry(key: name, value: check)
                  in health.checks.entries)
                Container(
                  margin: const EdgeInsets.only(top: 8),
                  padding: const EdgeInsets.symmetric(
                    horizontal: 12,
                    vertical: 8,
                  ),
                  decoration: BoxDecoration(
                    color: BrandColors.background,
                    borderRadius: BorderRadius.circular(8),
                  ),
                  child: Row(
                    children: [
                      Expanded(child: Text(_serviceLabels[name] ?? name)),
                      Text(
                        check.up ? 'يعمل' : 'متوقف',
                        style: TextStyle(
                          fontWeight: FontWeight.w700,
                          color: check.up
                              ? BrandColors.primary
                              : BrandColors.danger,
                        ),
                      ),
                    ],
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}
