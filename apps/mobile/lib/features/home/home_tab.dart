import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/api/shop_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import '../catalog/category_screen.dart';
import '../catalog/product_screen.dart';
import '../search/search_screen.dart';

/// Spec screen 4: logo, search bar, banners, categories, daily offers,
/// featured products, popular stores, recommendations.
class HomeTab extends StatefulWidget {
  const HomeTab({super.key, required this.onOpenCategories});

  final VoidCallback onOpenCategories;

  @override
  State<HomeTab> createState() => _HomeTabState();
}

class _HomeTabState extends State<HomeTab> {
  Future<HomeData>? _home;
  bool? _signedIn;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // Reload when the customer signs in or out (recommendations change).
    final signedIn = AppScope.of(context).session.signedIn;
    if (_home == null || signedIn != _signedIn) {
      _signedIn = signedIn;
      _home = AppScope.of(context).api.home();
    }
  }

  Future<void> _refresh() async {
    final next = AppScope.of(context).api.home();
    setState(() => _home = next);
    await next.catchError((_) => const HomeData());
  }

  void _push(Widget screen) =>
      Navigator.of(context)
          .push(MaterialPageRoute<void>(builder: (_) => screen));

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    return ListenableBuilder(
      listenable: scope.session,
      builder: (context, _) {
        if (scope.session.signedIn != _signedIn) {
          _signedIn = scope.session.signedIn;
          _home = scope.api.home();
        }
        return Scaffold(
          body: SafeArea(
            child: RefreshIndicator(
              onRefresh: _refresh,
              child: FutureBuilder(
                future: _home,
                builder: (context, snapshot) => CustomScrollView(
                  slivers: [
                    SliverToBoxAdapter(child: _header(context)),
                    if (snapshot.hasError)
                      SliverToBoxAdapter(child: _error(snapshot.error))
                    else if (snapshot.data case final home?)
                      ..._sections(home, scope.api)
                    else
                      const SliverToBoxAdapter(
                        child: Padding(
                          padding: EdgeInsets.all(48),
                          child: Center(child: CircularProgressIndicator()),
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        );
      },
    );
  }

  Widget _header(BuildContext context) => Padding(
    padding: const EdgeInsets.fromLTRB(16, 12, 16, 8),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Image.asset(
              'assets/images/logo.png',
              height: 36,
              excludeFromSemantics: true,
            ),
            const SizedBox(width: 8),
            const Text(
              'ترياق ماركت',
              style: TextStyle(
                fontSize: 20,
                fontWeight: FontWeight.w800,
                color: BrandColors.primaryDark,
              ),
            ),
            const SizedBox(width: 8),
            const Icon(
              Icons.location_on_outlined,
              size: 18,
              color: BrandColors.textMuted,
            ),
            // Gives way (and is cut short) before the name on narrow phones.
            const Expanded(
              child: Text(
                'التوصيل إلى: سوريا',
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                textAlign: TextAlign.end,
                style: TextStyle(fontSize: 12, color: BrandColors.textMuted),
              ),
            ),
          ],
        ),
        const SizedBox(height: 10),
        Semantics(
          button: true,
          label: 'ابحث عن منتج',
          child: InkWell(
            borderRadius: BorderRadius.circular(14),
            onTap: () => _push(const SearchScreen()),
            child: Container(
              height: 48,
              padding: const EdgeInsets.symmetric(horizontal: 14),
              decoration: BoxDecoration(
                color: BrandColors.surface,
                borderRadius: BorderRadius.circular(14),
                border: Border.all(color: BrandColors.border),
              ),
              child: const Row(
                children: [
                  Icon(Icons.search, color: BrandColors.textMuted),
                  SizedBox(width: 8),
                  Expanded(
                    child: Text(
                      'ابحث عن منتج، ماركة، أو قسم',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(color: BrandColors.textMuted),
                    ),
                  ),
                ],
              ),
            ),
          ),
        ),
      ],
    ),
  );

  Widget _error(Object? error) => Padding(
    padding: const EdgeInsets.all(32),
    child: Column(
      children: [
        Text(
          error is ApiException ? error.message : 'تعذّر تحميل الصفحة.',
          textAlign: TextAlign.center,
          style: const TextStyle(color: BrandColors.danger),
        ),
        TextButton(onPressed: _refresh, child: const Text('إعادة المحاولة')),
      ],
    ),
  );

  List<Widget> _sections(HomeData home, ApiClient api) => [
    if (home.banners.isNotEmpty)
      SliverToBoxAdapter(
        child: _Banners(
          banners: home.banners,
          onTap: (b) => _openCategorySlug(b.categorySlug),
        ),
      ),
    if (home.categories.isNotEmpty) ...[
      _title('الأقسام', action: 'الكل', onAction: widget.onOpenCategories),
      SliverToBoxAdapter(
        child: SizedBox(
          height: 104,
          child: ListView.separated(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.symmetric(horizontal: 16),
            itemCount: home.categories.length,
            separatorBuilder: (_, _) => const SizedBox(width: 12),
            itemBuilder: (context, i) {
              final c = home.categories[i];
              return InkWell(
                borderRadius: BorderRadius.circular(12),
                onTap: () => _openCategorySlug(c.slug),
                child: SizedBox(
                  width: 76,
                  child: Column(
                    children: [
                      CircleAvatar(
                        radius: 28,
                        backgroundColor: const Color(0xFFECFDF5),
                        child: Icon(
                          categoryIcon(c.icon),
                          color: BrandColors.primary,
                        ),
                      ),
                      const SizedBox(height: 6),
                      Text(
                        c.nameAr,
                        maxLines: 2,
                        textAlign: TextAlign.center,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(fontSize: 12, height: 1.2),
                      ),
                    ],
                  ),
                ),
              );
            },
          ),
        ),
      ),
    ],
    if (home.dailyOffers.isNotEmpty) ...[
      _title('عروض اليوم'),
      _row(home.dailyOffers),
    ],
    if (home.featured.isNotEmpty) ...[
      _title('وصل حديثاً'),
      _row(home.featured),
    ],
    if (home.popularStores.isNotEmpty) ...[
      _title('متاجر مميزة'),
      SliverToBoxAdapter(
        child: SizedBox(
          height: 92,
          child: ListView.separated(
            scrollDirection: Axis.horizontal,
            padding: const EdgeInsets.symmetric(horizontal: 16),
            itemCount: home.popularStores.length,
            separatorBuilder: (_, _) => const SizedBox(width: 10),
            itemBuilder: (context, i) {
              final s = home.popularStores[i];
              return Container(
                width: 160,
                padding: const EdgeInsets.all(10),
                decoration: BoxDecoration(
                  color: BrandColors.surface,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: BrandColors.border),
                ),
                child: Row(
                  children: [
                    const CircleAvatar(
                      radius: 18,
                      backgroundColor: Color(0xFFECFDF5),
                      child: Icon(
                        Icons.storefront,
                        color: BrandColors.primary,
                        size: 20,
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            s.name,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(
                              fontWeight: FontWeight.w700,
                              fontSize: 13,
                            ),
                          ),
                          Text(
                            '${s.city} · ${s.offersCount} عرض',
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: const TextStyle(
                              fontSize: 11,
                              color: BrandColors.textMuted,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
              );
            },
          ),
        ),
      ),
    ],
    if (home.recommended.isNotEmpty) ...[
      _title('مقترح لك'),
      SliverPadding(
        padding: const EdgeInsets.symmetric(horizontal: 16),
        sliver: SliverGrid.builder(
          gridDelegate: productGridDelegate,
          itemCount: home.recommended.length,
          itemBuilder: (context, i) => ProductCard(
            product: home.recommended[i],
            onTap: () =>
                _push(ProductScreen(api: api, slug: home.recommended[i].slug)),
          ),
        ),
      ),
    ],
    const SliverToBoxAdapter(child: SizedBox(height: 24)),
  ];

  Future<void> _openCategorySlug(String slug) async {
    final api = AppScope.of(context).api;
    try {
      final tree = await api.categories();
      CategoryNode? find(List<CategoryNode> nodes) {
        for (final n in nodes) {
          if (n.slug == slug) return n;
          if (find(n.children) case final found?) return found;
        }
        return null;
      }

      final node = find(tree);
      if (node != null && mounted) {
        _push(CategoryScreen(api: api, category: node));
      }
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message);
    }
  }

  Widget _title(String text, {String? action, VoidCallback? onAction}) =>
      SliverToBoxAdapter(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(16, 20, 16, 8),
          child: Row(
            children: [
              Expanded(
                child: Semantics(
                  header: true,
                  child: Text(
                    text,
                    style: const TextStyle(
                      fontSize: 18,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ),
              if (action != null)
                TextButton(onPressed: onAction, child: Text(action)),
            ],
          ),
        ),
      );

  Widget _row(List<ProductSummary> products) => SliverToBoxAdapter(
    child: SizedBox(
      height: 290,
      child: ListView.separated(
        scrollDirection: Axis.horizontal,
        padding: const EdgeInsets.symmetric(horizontal: 16),
        itemCount: products.length,
        separatorBuilder: (_, _) => const SizedBox(width: 12),
        itemBuilder: (context, i) => SizedBox(
          width: 160,
          child: ProductCard(
            product: products[i],
            onTap: () => _push(
              ProductScreen(
                api: AppScope.of(context).api,
                slug: products[i].slug,
              ),
            ),
          ),
        ),
      ),
    ),
  );
}

class _Banners extends StatefulWidget {
  const _Banners({required this.banners, required this.onTap});

  final List<HomeBanner> banners;
  final void Function(HomeBanner) onTap;

  @override
  State<_Banners> createState() => _BannersState();
}

class _BannersState extends State<_Banners> {
  final _controller = PageController(viewportFraction: 0.92);
  Timer? _timer;
  int _page = 0;

  @override
  void initState() {
    super.initState();
    if (widget.banners.length > 1) {
      _timer = Timer.periodic(const Duration(seconds: 6), (_) {
        if (!_controller.hasClients) return;
        _controller.animateToPage(
          (_page + 1) % widget.banners.length,
          duration: const Duration(milliseconds: 400),
          curve: Curves.easeOut,
        );
      });
    }
  }

  @override
  void dispose() {
    _timer?.cancel();
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => SizedBox(
    height: 160,
    child: PageView.builder(
      controller: _controller,
      itemCount: widget.banners.length,
      onPageChanged: (p) => _page = p,
      itemBuilder: (context, i) {
        final b = widget.banners[i];
        return Padding(
          padding: const EdgeInsets.symmetric(horizontal: 4, vertical: 4),
          child: Material(
            color: Color(b.color),
            borderRadius: BorderRadius.circular(16),
            child: InkWell(
              borderRadius: BorderRadius.circular(16),
              onTap: () => widget.onTap(b),
              child: Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: 18,
                  vertical: 12,
                ),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Text(
                      b.titleAr,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        color: Colors.white,
                        fontSize: 20,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      b.subtitleAr,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(color: Colors.white70),
                    ),
                    const SizedBox(height: 10),
                    const Text(
                      'تسوّق الآن ←',
                      style: TextStyle(
                        color: Colors.white,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          ),
        );
      },
    ),
  );
}
