import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/api/shop_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import '../catalog/product_screen.dart';

const _sorts = {
  'relevance': 'الأكثر صلة',
  'price_asc': 'السعر: من الأقل',
  'price_desc': 'السعر: من الأعلى',
  'newest': 'الأحدث',
  'popular': 'الأكثر طلباً',
};

/// Spec screen 6: suggestions while typing, recent and popular searches,
/// results with filters (category, brand, store, price, availability) and
/// sorting. Works with Arabic and English names; spelling variants match.
class SearchScreen extends StatefulWidget {
  const SearchScreen({super.key, this.initial = const SearchQuery()});

  final SearchQuery initial;

  @override
  State<SearchScreen> createState() => _SearchScreenState();
}

class _SearchScreenState extends State<SearchScreen> {
  late final _text = TextEditingController(text: widget.initial.q);
  late SearchQuery _query = widget.initial;
  Timer? _debounce;
  Suggestions? _suggestions;
  List<String> _popular = const [];

  /// Null until the first search runs.
  SearchResult? _result;
  final _products = <ProductSummary>[];
  bool _loading = false;
  String? _error;

  ApiClient get _api => AppScope.of(context).api;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) {
      _api
          .popularSearches()
          .then((p) {
            if (mounted) setState(() => _popular = p);
          })
          .catchError((_) {});
      if (widget.initial.q.isNotEmpty || widget.initial.activeFilters > 0) {
        _run();
      }
    });
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _text.dispose();
    super.dispose();
  }

  void _onChanged(String value) {
    _debounce?.cancel();
    setState(() => _result = null);
    if (value.trim().length < 2) {
      setState(() => _suggestions = null);
      return;
    }
    _debounce = Timer(const Duration(milliseconds: 250), () async {
      try {
        final s = await _api.autocomplete(value.trim());
        if (mounted && _text.text == value) setState(() => _suggestions = s);
      } on ApiException {
        // Suggestions are optional.
      }
    });
  }

  void _submit(String value) {
    _debounce?.cancel();
    _query = _query.copyWith(q: value.trim());
    if (value.trim().isNotEmpty) {
      AppScope.of(context).shop.rememberSearch(value.trim());
    }
    _run();
  }

  Future<void> _run({bool more = false}) async {
    if (_loading) return;
    setState(() {
      _loading = true;
      _error = null;
      _suggestions = null;
      if (!more) _products.clear();
    });
    try {
      final page = more ? (_result?.page ?? 0) + 1 : 1;
      final result = await _api.search(_query, page: page);
      if (!mounted) return;
      setState(() {
        _result = result;
        _products.addAll(result.products);
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _useQuery(String q) {
    _text.text = q;
    _submit(q);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        titleSpacing: 0,
        title: TextField(
          controller: _text,
          autofocus: widget.initial.q.isEmpty,
          textInputAction: TextInputAction.search,
          onChanged: _onChanged,
          onSubmitted: _submit,
          inputFormatters: [LengthLimitingTextInputFormatter(100)],
          decoration: InputDecoration(
            hintText: 'ابحث عن منتج، ماركة، أو قسم',
            border: InputBorder.none,
            suffixIcon: IconButton(
              tooltip: 'مسح',
              icon: const Icon(Icons.close),
              onPressed: () {
                _text.clear();
                setState(() {
                  _suggestions = null;
                  _result = null;
                  _products.clear();
                  _query = const SearchQuery();
                });
              },
            ),
          ),
        ),
        actions: [
          IconButton(
            tooltip: 'بحث',
            icon: const Icon(Icons.search),
            onPressed: () => _submit(_text.text),
          ),
        ],
      ),
      body: _body(),
    );
  }

  Widget _body() {
    if (_suggestions case final s? when _result == null) {
      return _suggestionList(s);
    }
    if (_result == null && !_loading && _error == null) return _startPage();
    return _results();
  }

  Widget _startPage() {
    final shop = AppScope.of(context).shop;
    return ListenableBuilder(
      listenable: shop,
      builder: (context, _) => ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (shop.recentSearches.isNotEmpty) ...[
            Row(
              children: [
                const Expanded(
                  child: Text(
                    'عمليات البحث الأخيرة',
                    style: TextStyle(fontWeight: FontWeight.w700),
                  ),
                ),
                TextButton(
                  onPressed: shop.clearRecent,
                  child: const Text('مسح'),
                ),
              ],
            ),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final q in shop.recentSearches)
                  ActionChip(
                    avatar: const Icon(Icons.history, size: 18),
                    label: Text(q),
                    onPressed: () => _useQuery(q),
                  ),
              ],
            ),
            const SizedBox(height: 20),
          ],
          if (_popular.isNotEmpty) ...[
            const Text(
              'الأكثر بحثاً',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final q in _popular)
                  ActionChip(
                    avatar: const Icon(
                      Icons.trending_up,
                      size: 18,
                      color: BrandColors.primary,
                    ),
                    label: Text(q),
                    onPressed: () => _useQuery(q),
                  ),
              ],
            ),
          ],
          if (shop.recentSearches.isEmpty && _popular.isEmpty)
            const Padding(
              padding: EdgeInsets.only(top: 48),
              child: Text(
                'اكتب اسم منتج أو ماركة، بالعربي أو بالإنجليزي.',
                textAlign: TextAlign.center,
                style: TextStyle(color: BrandColors.textMuted),
              ),
            ),
        ],
      ),
    );
  }

  Widget _suggestionList(Suggestions s) => ListView(
    children: [
      ListTile(
        leading: const Icon(Icons.search),
        title: Text('ابحث عن «${_text.text.trim()}»'),
        onTap: () => _submit(_text.text),
      ),
      for (final (slug, name) in s.categories)
        ListTile(
          leading: const Icon(
            Icons.grid_view_outlined,
            color: BrandColors.primary,
          ),
          title: Text(name),
          subtitle: const Text('قسم'),
          onTap: () {
            _query = _query.copyWith(q: '', category: () => slug);
            _text.clear();
            _run();
          },
        ),
      for (final (slug, name) in s.products)
        ListTile(
          leading: const Icon(Icons.shopping_bag_outlined),
          title: Text(name),
          onTap: () => Navigator.of(context).push(
            MaterialPageRoute<void>(
              builder: (_) => ProductScreen(api: _api, slug: slug),
            ),
          ),
        ),
    ],
  );

  Widget _results() {
    final result = _result;
    return NotificationListener<ScrollNotification>(
      onNotification: (n) {
        if (result != null &&
            result.page < result.lastPage &&
            n.metrics.pixels > n.metrics.maxScrollExtent - 400) {
          _run(more: true);
        }
        return false;
      },
      child: CustomScrollView(
        slivers: [
          SliverToBoxAdapter(
            child: Padding(
              padding: const EdgeInsets.fromLTRB(16, 8, 8, 0),
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      result == null ? '' : '${result.total} نتيجة',
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ),
                  Badge(
                    isLabelVisible: _query.activeFilters > 0,
                    label: Text('${_query.activeFilters}'),
                    child: TextButton.icon(
                      onPressed: result == null ? null : _openFilters,
                      icon: const Icon(Icons.tune),
                      label: const Text('فلترة'),
                    ),
                  ),
                  PopupMenuButton<String>(
                    tooltip: 'ترتيب',
                    initialValue: _query.sort,
                    onSelected: (s) {
                      _query = _query.copyWith(sort: s);
                      _run();
                    },
                    itemBuilder: (_) => [
                      for (final e in _sorts.entries)
                        PopupMenuItem(value: e.key, child: Text(e.value)),
                    ],
                    child: Padding(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 8,
                        vertical: 12,
                      ),
                      child: Row(
                        children: [
                          const Icon(Icons.sort, size: 20),
                          const SizedBox(width: 4),
                          Text(_sorts[_query.sort]!),
                        ],
                      ),
                    ),
                  ),
                ],
              ),
            ),
          ),
          if (result?.engine == 'database')
            const SliverToBoxAdapter(
              child: Padding(
                padding: EdgeInsets.symmetric(horizontal: 16),
                child: Text(
                  'البحث المتقدم متوقف مؤقتاً؛ النتائج مبسّطة.',
                  style: TextStyle(fontSize: 12, color: Color(0xFFD97706)),
                ),
              ),
            ),
          SliverPadding(
            padding: const EdgeInsets.all(16),
            sliver: SliverGrid.builder(
              gridDelegate: productGridDelegate,
              itemCount: _products.length,
              itemBuilder: (context, i) => ProductCard(
                product: _products[i],
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) =>
                        ProductScreen(api: _api, slug: _products[i].slug),
                  ),
                ),
              ),
            ),
          ),
          SliverToBoxAdapter(
            child: _loading
                ? const Padding(
                    padding: EdgeInsets.all(24),
                    child: Center(child: CircularProgressIndicator()),
                  )
                : _error != null
                ? Padding(
                    padding: const EdgeInsets.all(16),
                    child: Column(
                      children: [
                        Text(
                          _error!,
                          style: const TextStyle(color: BrandColors.danger),
                        ),
                        TextButton(
                          onPressed: _run,
                          child: const Text('إعادة المحاولة'),
                        ),
                      ],
                    ),
                  )
                : _products.isEmpty
                ? Padding(
                    padding: const EdgeInsets.all(32),
                    child: Column(
                      children: [
                        const Icon(
                          Icons.search_off,
                          size: 48,
                          color: BrandColors.textMuted,
                        ),
                        const SizedBox(height: 8),
                        const Text(
                          'لا توجد نتائج',
                          style: TextStyle(fontWeight: FontWeight.w700),
                        ),
                        if (_query.activeFilters > 0)
                          TextButton(
                            onPressed: () {
                              _query = _query.clearFilters();
                              _run();
                            },
                            child: const Text('إزالة الفلاتر'),
                          ),
                      ],
                    ),
                  )
                : const SizedBox(height: 24),
          ),
        ],
      ),
    );
  }

  Future<void> _openFilters() async {
    final result = _result;
    if (result == null) return;
    final next = await showModalBottomSheet<SearchQuery>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => _FilterSheet(query: _query, result: result),
    );
    if (next != null) {
      _query = next;
      _run();
    }
  }
}

class _FilterSheet extends StatefulWidget {
  const _FilterSheet({required this.query, required this.result});

  final SearchQuery query;
  final SearchResult result;

  @override
  State<_FilterSheet> createState() => _FilterSheetState();
}

class _FilterSheetState extends State<_FilterSheet> {
  late SearchQuery _q = widget.query;
  late final _min = TextEditingController(
    text: widget.query.minPrice?.toString() ?? '',
  );
  late final _max = TextEditingController(
    text: widget.query.maxPrice?.toString() ?? '',
  );

  @override
  void dispose() {
    _min.dispose();
    _max.dispose();
    super.dispose();
  }

  Widget _section(String title, List<Widget> chips) => chips.isEmpty
      ? const SizedBox.shrink()
      : Padding(
          padding: const EdgeInsets.only(bottom: 16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
              const SizedBox(height: 8),
              Wrap(spacing: 8, runSpacing: 8, children: chips),
            ],
          ),
        );

  @override
  Widget build(BuildContext context) {
    final r = widget.result;
    int? pounds(String s) => int.tryParse(s.replaceAll(RegExp(r'[^0-9]'), ''));
    return Padding(
      padding: EdgeInsets.fromLTRB(
        16,
        0,
        16,
        16 + MediaQuery.viewInsetsOf(context).bottom,
      ),
      child: SingleChildScrollView(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const Text(
              'فلترة النتائج',
              style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800),
            ),
            const SizedBox(height: 16),
            _section('القسم', [
              for (final f in r.categories)
                ChoiceChip(
                  label: Text('${f.label} (${f.count})'),
                  selected: _q.category == f.value,
                  onSelected: (on) => setState(
                    () => _q = _q.copyWith(category: () => on ? f.value : null),
                  ),
                ),
            ]),
            _section('الماركة', [
              for (final f in r.brands)
                FilterChip(
                  label: Text('${f.label} (${f.count})'),
                  selected: _q.brands.contains(f.value),
                  onSelected: (on) => setState(
                    () => _q = _q.copyWith(
                      brands: on
                          ? {..._q.brands, f.value}
                          : ({..._q.brands}..remove(f.value)),
                    ),
                  ),
                ),
            ]),
            _section('المتجر', [
              for (final f in r.stores)
                FilterChip(
                  label: Text('${f.label} (${f.count})'),
                  selected: _q.stores.contains(int.parse(f.value)),
                  onSelected: (on) {
                    final id = int.parse(f.value);
                    setState(
                      () => _q = _q.copyWith(
                        stores: on
                            ? {..._q.stores, id}
                            : ({..._q.stores}..remove(id)),
                      ),
                    );
                  },
                ),
            ]),
            const Text(
              'السعر (ل.س)',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: _min,
                    keyboardType: TextInputType.number,
                    decoration: const InputDecoration(
                      labelText: 'من',
                      border: OutlineInputBorder(),
                    ),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: TextField(
                    controller: _max,
                    keyboardType: TextInputType.number,
                    decoration: const InputDecoration(
                      labelText: 'إلى',
                      border: OutlineInputBorder(),
                    ),
                  ),
                ),
              ],
            ),
            SwitchListTile(
              contentPadding: EdgeInsets.zero,
              title: const Text('المتوفر فقط'),
              value: _q.inStock,
              onChanged: (v) => setState(() => _q = _q.copyWith(inStock: v)),
            ),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton(
                    onPressed: () =>
                        Navigator.of(context).pop(widget.query.clearFilters()),
                    child: const Text('إعادة الضبط'),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: FilledButton(
                    onPressed: () => Navigator.of(context).pop(
                      _q.copyWith(
                        minPrice: () => pounds(_min.text),
                        maxPrice: () => pounds(_max.text),
                      ),
                    ),
                    child: const Text('عرض النتائج'),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
