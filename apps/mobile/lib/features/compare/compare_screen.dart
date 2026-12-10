import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/shop_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import '../catalog/product_screen.dart';

/// Spec screen 8: 2–4 products side by side. The best value in each row is
/// marked, and rows where the products differ stand out.
class CompareScreen extends StatefulWidget {
  const CompareScreen({super.key});

  @override
  State<CompareScreen> createState() => _CompareScreenState();
}

class _CompareScreenState extends State<CompareScreen> {
  Future<CompareResult>? _result;
  List<String> _slugs = const [];
  bool _onlyDifferences = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _load();
  }

  void _load() {
    final items = AppScope.of(context).shop.compare;
    final slugs = [for (final c in items) c.slug];
    if (slugs.join(',') == _slugs.join(',') && _result != null) return;
    _slugs = slugs;
    _result = slugs.length >= 2
        ? AppScope.of(context).api.compare(slugs)
        : null;
  }

  @override
  Widget build(BuildContext context) {
    final shop = AppScope.of(context).shop;
    return ListenableBuilder(
      listenable: shop,
      builder: (context, _) {
        _load();
        return Scaffold(
          appBar: AppBar(
            title: const Text('المقارنة'),
            actions: [
              if (shop.compare.isNotEmpty)
                TextButton(
                  onPressed: shop.clearCompare,
                  child: const Text('مسح الكل'),
                ),
            ],
          ),
          body: _slugs.length < 2
              ? _empty(shop.compare.length)
              : FutureBuilder(
                  future: _result,
                  builder: (context, snapshot) {
                    if (snapshot.hasError) {
                      final e = snapshot.error;
                      return Center(
                        child: Text(
                          e is ApiException ? e.message : 'تعذّرت المقارنة.',
                          style: const TextStyle(color: BrandColors.danger),
                        ),
                      );
                    }
                    final r = snapshot.data;
                    if (r == null) {
                      return const Center(child: CircularProgressIndicator());
                    }
                    return _table(r);
                  },
                ),
        );
      },
    );
  }

  Widget _empty(int count) => Center(
    child: Padding(
      padding: const EdgeInsets.all(32),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(
            Icons.compare_arrows,
            size: 64,
            color: BrandColors.textMuted,
          ),
          const SizedBox(height: 12),
          Text(
            count == 0
                ? 'لم تضف منتجات للمقارنة بعد'
                : 'أضف منتجاً آخر على الأقل',
            style: const TextStyle(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 4),
          const Text(
            'من صفحة أي منتج اضغط «قارن». حتى 4 منتجات.',
            textAlign: TextAlign.center,
            style: TextStyle(color: BrandColors.textMuted),
          ),
        ],
      ),
    ),
  );

  Widget _table(CompareResult r) {
    const colWidth = 150.0;
    const labelWidth = 110.0;
    final rows = _onlyDifferences
        ? r.rows.where((row) => row.differs).toList()
        : r.rows;
    final shop = AppScope.of(context).shop;

    Widget cell(Widget child, {Color? color, double width = colWidth}) =>
        Container(
          width: width,
          padding: const EdgeInsets.all(10),
          color: color,
          alignment: AlignmentDirectional.centerStart,
          child: child,
        );

    return Column(
      children: [
        SwitchListTile(
          title: const Text('إظهار الاختلافات فقط'),
          value: _onlyDifferences,
          onChanged: (v) => setState(() => _onlyDifferences = v),
        ),
        Expanded(
          child: SingleChildScrollView(
            child: SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      cell(const SizedBox.shrink(), width: labelWidth),
                      for (final p in r.products)
                        cell(
                          InkWell(
                            onTap: () => Navigator.of(context).push(
                              MaterialPageRoute<void>(
                                builder: (_) => ProductScreen(
                                  api: AppScope.of(context).api,
                                  slug: p.slug,
                                ),
                              ),
                            ),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                SizedBox(
                                  height: 110,
                                  width: colWidth,
                                  child: NetImage(
                                    p.imageUrl,
                                    fit: BoxFit.contain,
                                  ),
                                ),
                                Text(
                                  p.nameAr,
                                  maxLines: 2,
                                  overflow: TextOverflow.ellipsis,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                                TextButton.icon(
                                  style: TextButton.styleFrom(
                                    padding: EdgeInsets.zero,
                                    foregroundColor: BrandColors.danger,
                                  ),
                                  onPressed: () => shop.toggleCompare((
                                    slug: p.slug,
                                    name: p.nameAr,
                                    imageUrl: p.imageUrl,
                                  )),
                                  icon: const Icon(Icons.close, size: 16),
                                  label: const Text('إزالة'),
                                ),
                              ],
                            ),
                          ),
                        ),
                    ],
                  ),
                  for (final (i, row) in rows.indexed)
                    Container(
                      decoration: BoxDecoration(
                        color: i.isEven
                            ? BrandColors.background
                            : BrandColors.surface,
                        border: row.differs
                            ? const BorderDirectional(
                                start: BorderSide(
                                  color: BrandColors.accent,
                                  width: 3,
                                ),
                              )
                            : null,
                      ),
                      child: Row(
                        children: [
                          cell(
                            Text(
                              row.label,
                              style: const TextStyle(
                                color: BrandColors.textMuted,
                                fontSize: 13,
                              ),
                            ),
                            width: labelWidth,
                          ),
                          for (var c = 0; c < r.products.length; c++)
                            cell(
                              Row(
                                children: [
                                  Flexible(
                                    child: Text(
                                      row.display(c),
                                      style: TextStyle(
                                        fontWeight: row.best.contains(c)
                                            ? FontWeight.w800
                                            : FontWeight.w500,
                                        color: row.best.contains(c)
                                            ? BrandColors.primary
                                            : BrandColors.text,
                                      ),
                                    ),
                                  ),
                                  if (row.best.contains(c)) ...[
                                    const SizedBox(width: 4),
                                    const Icon(
                                      Icons.emoji_events,
                                      size: 16,
                                      color: BrandColors.accent,
                                      semanticLabel: 'الأفضل',
                                    ),
                                  ],
                                ],
                              ),
                            ),
                        ],
                      ),
                    ),
                ],
              ),
            ),
          ),
        ),
      ],
    );
  }
}
