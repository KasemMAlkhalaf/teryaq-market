import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/theme.dart';
import 'catalog_widgets.dart';
import 'product_screen.dart';

/// One category: its sub-categories as chips, then its products (including
/// those of sub-categories), loading more as you scroll.
class CategoryScreen extends StatefulWidget {
  const CategoryScreen({super.key, required this.api, required this.category});

  final ApiClient api;
  final CategoryNode category;

  @override
  State<CategoryScreen> createState() => _CategoryScreenState();
}

class _CategoryScreenState extends State<CategoryScreen> {
  final _products = <ProductSummary>[];
  int _page = 0;
  bool _hasMore = true;
  bool _loading = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _loadMore();
  }

  Future<void> _loadMore() async {
    if (_loading || !_hasMore) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final page = await widget.api.products(
        category: widget.category.slug,
        page: _page + 1,
      );
      if (!mounted) return;
      setState(() {
        _products.addAll(page.items);
        _page = page.page;
        _hasMore = page.hasMore;
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _open(Widget screen) =>
      Navigator.of(context)
          .push(MaterialPageRoute<void>(builder: (_) => screen));

  @override
  Widget build(BuildContext context) {
    final children = widget.category.children;
    return Scaffold(
      appBar: AppBar(title: Text(widget.category.nameAr)),
      body: NotificationListener<ScrollNotification>(
        onNotification: (n) {
          if (n.metrics.pixels > n.metrics.maxScrollExtent - 400) _loadMore();
          return false;
        },
        child: CustomScrollView(
          slivers: [
            if (children.isNotEmpty)
              SliverToBoxAdapter(
                child: SizedBox(
                  height: 56,
                  child: ListView.separated(
                    scrollDirection: Axis.horizontal,
                    padding: const EdgeInsets.symmetric(
                      horizontal: 16,
                      vertical: 8,
                    ),
                    itemCount: children.length,
                    separatorBuilder: (_, _) => const SizedBox(width: 8),
                    itemBuilder: (context, i) => ActionChip(
                      avatar: Icon(
                        categoryIcon(children[i].icon),
                        size: 18,
                        color: BrandColors.primary,
                      ),
                      label: Text(children[i].nameAr),
                      onPressed: () => _open(
                        CategoryScreen(api: widget.api, category: children[i]),
                      ),
                    ),
                  ),
                ),
              ),
            SliverPadding(
              padding: const EdgeInsets.all(16),
              sliver: SliverGrid.builder(
                gridDelegate: const SliverGridDelegateWithMaxCrossAxisExtent(
                  maxCrossAxisExtent: 220,
                  mainAxisSpacing: 12,
                  crossAxisSpacing: 12,
                  childAspectRatio: 0.58,
                ),
                itemCount: _products.length,
                itemBuilder: (context, i) => ProductCard(
                  product: _products[i],
                  onTap: () => _open(
                    ProductScreen(api: widget.api, slug: _products[i].slug),
                  ),
                ),
              ),
            ),
            SliverToBoxAdapter(child: _footer()),
          ],
        ),
      ),
    );
  }

  Widget _footer() {
    if (_loading) {
      return const Padding(
        padding: EdgeInsets.all(24),
        child: Center(child: CircularProgressIndicator()),
      );
    }
    if (_error case final error?) {
      return Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          children: [
            Text(error, style: const TextStyle(color: BrandColors.danger)),
            TextButton(
              onPressed: _loadMore,
              child: const Text('إعادة المحاولة'),
            ),
          ],
        ),
      );
    }
    if (_products.isEmpty) {
      return const Padding(
        padding: EdgeInsets.all(32),
        child: Center(child: Text('لا توجد منتجات في هذا القسم بعد.')),
      );
    }
    return const SizedBox(height: 24);
  }
}
