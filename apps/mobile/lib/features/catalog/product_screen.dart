import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/config.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../cart/cart_screen.dart';
import '../compare/compare_screen.dart';
import 'catalog_widgets.dart';

/// Spec screen 7: pictures, variant choice, every store's offer for the
/// chosen variant (cheapest first), warranty and return policy, specs,
/// description and similar products. Actions: add to cart, buy now,
/// favorite, compare, share.
class ProductScreen extends StatefulWidget {
  const ProductScreen({super.key, required this.api, required this.slug});

  final ApiClient api;
  final String slug;

  @override
  State<ProductScreen> createState() => _ProductScreenState();
}

class _ProductScreenState extends State<ProductScreen> {
  late Future<ProductDetail> _product = widget.api.product(widget.slug);
  late final Future<List<ProductSummary>> _similar = widget.api
      .similar(widget.slug)
      .catchError((_) => <ProductSummary>[]);
  Map<String, String>? _selected;
  int _quantity = 1;
  bool _adding = false;
  bool _favoriteSeeded = false;

  Variant _variantFor(ProductDetail p) {
    final wanted = _selected;
    if (wanted != null) {
      for (final v in p.variants) {
        if (wanted.entries.every((e) => v.options[e.key] == e.value)) return v;
      }
    }
    return p.variants.firstWhere(
      (v) => v.isDefault,
      orElse: () => p.variants.first,
    );
  }

  /// Choosing one option keeps the others if that combination exists.
  void _choose(ProductDetail p, Variant current, String name, String value) {
    final wanted = {...current.options, name: value};
    final exact = p.variants.where(
      (v) => wanted.entries.every((e) => v.options[e.key] == e.value),
    );
    final fallback = p.variants.firstWhere((v) => v.options[name] == value);
    setState(() {
      _selected = (exact.isNotEmpty ? exact.first : fallback).options;
      _quantity = 1;
    });
  }

  Future<void> _addToCart(Offer offer, {bool thenOpenCart = false}) async {
    if (!await ensureSignedIn(context) || !mounted) return;
    setState(() => _adding = true);
    try {
      await AppScope.of(context).shop.addToCart(offer.id, quantity: _quantity);
      if (!mounted) return;
      if (thenOpenCart) {
        await Navigator.of(context)
            .push(MaterialPageRoute<void>(builder: (_) => const CartScreen()));
      } else {
        showMessage(context, 'أُضيف إلى السلة من ${offer.store.name}');
      }
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message);
    } finally {
      if (mounted) setState(() => _adding = false);
    }
  }

  Future<void> _toggleFavorite(ProductDetail p) async {
    if (!await ensureSignedIn(context) || !mounted) return;
    final shop = AppScope.of(context).shop;
    try {
      await shop.toggleFavorite(p.id);
      if (mounted) {
        showMessage(
          context,
          shop.isFavorite(p.id) ? 'أُضيف إلى المفضلة' : 'أُزيل من المفضلة',
        );
      }
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message);
    }
  }

  void _toggleCompare(ProductDetail p) {
    final shop = AppScope.of(context).shop;
    final ok = shop.toggleCompare((
      slug: p.slug,
      name: p.nameAr,
      imageUrl: p.imageUrls.firstOrNull,
    ));
    if (!ok) {
      showMessage(context, 'يمكن مقارنة 4 منتجات كحد أقصى.');
    } else if (shop.inCompare(p.slug)) {
      ScaffoldMessenger.of(context)
        ..hideCurrentSnackBar()
        ..showSnackBar(
          SnackBar(
            content: Text('أُضيف للمقارنة (${shop.compare.length})'),
            action: shop.compare.length >= 2
                ? SnackBarAction(
                    label: 'قارن الآن',
                    onPressed: () => Navigator.of(context).push(
                      MaterialPageRoute<void>(
                        builder: (_) => const CompareScreen(),
                      ),
                    ),
                  )
                : null,
          ),
        );
    }
  }

  Future<void> _share(ProductDetail p) async {
    final link = '${webBaseUrl()}/products/${p.slug}';
    await Clipboard.setData(
      ClipboardData(text: '${p.nameAr} — ترياق ماركت\n$link'),
    );
    if (mounted) showMessage(context, 'نُسخ رابط المنتج');
  }

  @override
  Widget build(BuildContext context) {
    final shop = AppScope.of(context).shop;
    return FutureBuilder(
      future: _product,
      builder: (context, snapshot) {
        final p = snapshot.data;
        if (p != null && !_favoriteSeeded) {
          _favoriteSeeded = true;
          // The page knows whether it's a favorite even before the ids load.
          if (p.isFavorite) shop.markFavorite(p.id);
        }
        final variant = p == null ? null : _variantFor(p);
        final best = variant?.bestOffer;
        return ListenableBuilder(
          listenable: shop,
          builder: (context, _) => Scaffold(
            appBar: AppBar(
              actions: p == null
                  ? null
                  : [
                      IconButton(
                        tooltip: shop.isFavorite(p.id)
                            ? 'إزالة من المفضلة'
                            : 'أضف إلى المفضلة',
                        icon: Icon(
                          shop.isFavorite(p.id)
                              ? Icons.favorite
                              : Icons.favorite_border,
                          color: shop.isFavorite(p.id)
                              ? BrandColors.danger
                              : null,
                        ),
                        onPressed: () => _toggleFavorite(p),
                      ),
                      IconButton(
                        tooltip: 'مشاركة',
                        icon: const Icon(Icons.share_outlined),
                        onPressed: () => _share(p),
                      ),
                    ],
            ),
            body: snapshot.hasError
                ? Center(
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          snapshot.error is ApiException
                              ? (snapshot.error as ApiException).message
                              : '${snapshot.error}',
                          style: const TextStyle(color: BrandColors.danger),
                        ),
                        TextButton(
                          onPressed: () => setState(
                            () => _product = widget.api.product(widget.slug),
                          ),
                          child: const Text('إعادة المحاولة'),
                        ),
                      ],
                    ),
                  )
                : p == null
                ? const Center(child: CircularProgressIndicator())
                : _details(p, variant!, best, shop.inCompare(p.slug)),
            bottomNavigationBar: best == null ? null : _buyBar(best),
          ),
        );
      },
    );
  }

  Widget _details(
    ProductDetail p,
    Variant variant,
    Offer? best,
    bool inCompare,
  ) {
    final text = Theme.of(context).textTheme;
    return ListView(
      padding: const EdgeInsets.only(bottom: 32),
      children: [
        _Gallery(urls: p.imageUrls),
        Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (p.breadcrumb.isNotEmpty)
                Text(
                  p.breadcrumb.join(' ‹ '),
                  style: text.bodySmall?.copyWith(color: BrandColors.textMuted),
                ),
              if (p.brandName case final brand?)
                Text(
                  brand,
                  style: const TextStyle(
                    color: BrandColors.primary,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              Semantics(
                header: true,
                child: Text(
                  p.nameAr,
                  style: text.titleLarge?.copyWith(fontWeight: FontWeight.w800),
                ),
              ),
              const SizedBox(height: 8),
              Row(
                children: [
                  Expanded(
                    child: best != null
                        ? PriceText(
                            minor: best.priceMinor,
                            wasMinor: best.compareAtMinor,
                            large: true,
                          )
                        : const Text(
                            'غير متوفر حالياً',
                            style: TextStyle(
                              color: BrandColors.danger,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                  ),
                  OutlinedButton.icon(
                    onPressed: () => _toggleCompare(p),
                    icon: Icon(
                      inCompare ? Icons.check : Icons.compare_arrows,
                      size: 18,
                    ),
                    label: Text(inCompare ? 'في المقارنة' : 'قارن'),
                  ),
                ],
              ),
              for (final name in p.optionNames)
                ..._optionPicker(p, variant, name),
              const SizedBox(height: 16),
              Text(
                variant.offers.isEmpty
                    ? 'لا توجد عروض لهذا الخيار بعد'
                    : 'العروض من المتاجر (${variant.offers.length})',
                style: text.titleMedium?.copyWith(fontWeight: FontWeight.w700),
              ),
              for (final offer in variant.offers)
                _OfferTile(
                  offer: offer,
                  best: identical(offer, best),
                  onAdd: offer.inStock && !_adding
                      ? () => _addToCart(offer)
                      : null,
                ),
              if (p.specs.isNotEmpty) ...[
                const SizedBox(height: 16),
                Text(
                  'المواصفات',
                  style: text.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 8),
                Card(
                  child: Column(
                    children: [
                      for (final (i, s) in p.specs.indexed)
                        Container(
                          color: i.isEven ? BrandColors.background : null,
                          padding: const EdgeInsets.symmetric(
                            horizontal: 12,
                            vertical: 10,
                          ),
                          child: Row(
                            children: [
                              Expanded(
                                child: Text(
                                  s.nameAr,
                                  style: const TextStyle(
                                    color: BrandColors.textMuted,
                                  ),
                                ),
                              ),
                              Expanded(
                                child: Text(
                                  s.display,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                    ],
                  ),
                ),
              ],
              if (p.descriptionAr case final description?) ...[
                const SizedBox(height: 16),
                Text(
                  'الوصف',
                  style: text.titleMedium?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 4),
                Text(description, style: const TextStyle(height: 1.6)),
              ],
              const SizedBox(height: 16),
              const Text(
                'التقييمات والمراجعات تأتي قريباً.',
                style: TextStyle(fontSize: 12, color: BrandColors.textMuted),
              ),
            ],
          ),
        ),
        FutureBuilder(
          future: _similar,
          builder: (context, snapshot) {
            final similar = snapshot.data ?? const <ProductSummary>[];
            if (similar.isEmpty) return const SizedBox.shrink();
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 8, 16, 8),
                  child: Text(
                    'منتجات مشابهة',
                    style: text.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                SizedBox(
                  height: 290,
                  child: ListView.separated(
                    scrollDirection: Axis.horizontal,
                    padding: const EdgeInsets.symmetric(horizontal: 16),
                    itemCount: similar.length,
                    separatorBuilder: (_, _) => const SizedBox(width: 12),
                    itemBuilder: (context, i) => SizedBox(
                      width: 160,
                      child: ProductCard(
                        product: similar[i],
                        onTap: () => Navigator.of(context).push(
                          MaterialPageRoute<void>(
                            builder: (_) => ProductScreen(
                              api: widget.api,
                              slug: similar[i].slug,
                            ),
                          ),
                        ),
                      ),
                    ),
                  ),
                ),
              ],
            );
          },
        ),
      ],
    );
  }

  Widget _buyBar(Offer best) => SafeArea(
    child: Container(
      padding: const EdgeInsets.fromLTRB(12, 8, 12, 8),
      decoration: const BoxDecoration(
        color: BrandColors.surface,
        border: Border(top: BorderSide(color: BrandColors.border)),
      ),
      child: Row(
        children: [
          IconButton.outlined(
            tooltip: 'إنقاص',
            visualDensity: VisualDensity.compact,
            onPressed: _quantity > 1 ? () => setState(() => _quantity--) : null,
            icon: const Icon(Icons.remove, size: 18),
          ),
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: 8),
            child: Text(
              '$_quantity',
              style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 16),
            ),
          ),
          IconButton.outlined(
            tooltip: 'زيادة',
            visualDensity: VisualDensity.compact,
            onPressed: _quantity < (best.fewLeft ?? 50)
                ? () => setState(() => _quantity++)
                : null,
            icon: const Icon(Icons.add, size: 18),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: FilledButton(
              onPressed: _adding ? null : () => _addToCart(best),
              style: FilledButton.styleFrom(
                minimumSize: const Size.fromHeight(46),
              ),
              child: const Text('أضف للسلة'),
            ),
          ),
          const SizedBox(width: 8),
          OutlinedButton(
            onPressed: _adding
                ? null
                : () => _addToCart(best, thenOpenCart: true),
            style: OutlinedButton.styleFrom(minimumSize: const Size(0, 46)),
            child: const Text('اشترِ الآن'),
          ),
        ],
      ),
    ),
  );

  List<Widget> _optionPicker(ProductDetail p, Variant current, String name) {
    final values = <String>{for (final v in p.variants) ?v.options[name]}
        .toList();
    if (values.length < 2 && p.variants.length < 2) return const [];
    return [
      const SizedBox(height: 12),
      Text(
        '${optionLabel(name)}: ${current.options[name] ?? ''}',
        style: const TextStyle(fontWeight: FontWeight.w700),
      ),
      const SizedBox(height: 6),
      Wrap(
        spacing: 8,
        runSpacing: 8,
        children: [
          for (final value in values)
            ChoiceChip(
              label: Text(value),
              selected: current.options[name] == value,
              onSelected: (_) => _choose(p, current, name, value),
            ),
        ],
      ),
    ];
  }
}

class _Gallery extends StatefulWidget {
  const _Gallery({required this.urls});

  final List<String> urls;

  @override
  State<_Gallery> createState() => _GalleryState();
}

class _GalleryState extends State<_Gallery> {
  int _index = 0;

  @override
  Widget build(BuildContext context) {
    final urls = widget.urls;
    return AspectRatio(
      aspectRatio: 1,
      child: Stack(
        children: [
          if (urls.isEmpty)
            const NetImage(null)
          else
            PageView.builder(
              itemCount: urls.length,
              onPageChanged: (i) => setState(() => _index = i),
              itemBuilder: (_, i) => NetImage(urls[i], fit: BoxFit.contain),
            ),
          if (urls.length > 1)
            Positioned(
              bottom: 12,
              left: 0,
              right: 0,
              child: Row(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  for (var i = 0; i < urls.length; i++)
                    Container(
                      width: i == _index ? 18 : 8,
                      height: 8,
                      margin: const EdgeInsets.symmetric(horizontal: 3),
                      decoration: BoxDecoration(
                        color: i == _index
                            ? BrandColors.primary
                            : BrandColors.border,
                        borderRadius: BorderRadius.circular(4),
                      ),
                    ),
                ],
              ),
            ),
        ],
      ),
    );
  }
}

class _OfferTile extends StatelessWidget {
  const _OfferTile({required this.offer, required this.best, this.onAdd});

  final Offer offer;
  final bool best;

  /// Adds this store's offer to the cart; null when it can't be bought.
  final VoidCallback? onAdd;

  @override
  Widget build(BuildContext context) {
    final details = [
      offer.conditionLabel,
      if (offer.warrantyMonths case final m? when m > 0) 'كفالة $m شهر',
      offer.handlingDays <= 1
          ? 'يُجهَّز خلال يوم'
          : 'يُجهَّز خلال ${offer.handlingDays} أيام',
    ];
    return Container(
      margin: const EdgeInsets.only(top: 8),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: BrandColors.surface,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(
          color: best ? BrandColors.primary : BrandColors.border,
          width: best ? 1.5 : 1,
        ),
      ),
      child: Row(
        children: [
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                // Wraps on narrow phones instead of overflowing.
                Wrap(
                  crossAxisAlignment: WrapCrossAlignment.center,
                  spacing: 6,
                  children: [
                    const Icon(
                      Icons.storefront,
                      size: 18,
                      color: BrandColors.primary,
                    ),
                    Text(
                      offer.store.name,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    if (best)
                      const Text(
                        'أفضل سعر',
                        style: TextStyle(
                          color: BrandColors.accent,
                          fontSize: 12,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                  ],
                ),
                Text(
                  offer.store.city,
                  style: const TextStyle(
                    fontSize: 12,
                    color: BrandColors.textMuted,
                  ),
                ),
                const SizedBox(height: 4),
                Text(details.join(' · '), style: const TextStyle(fontSize: 12)),
                if (!offer.inStock)
                  const Text(
                    'نفدت الكمية',
                    style: TextStyle(fontSize: 12, color: BrandColors.danger),
                  )
                else if (offer.fewLeft case final n?)
                  Text(
                    'بقي $n فقط',
                    style: const TextStyle(
                      fontSize: 12,
                      color: Color(0xFFD97706),
                    ),
                  ),
                if (offer.store.returnPolicy case final policy?)
                  Text(
                    'الإرجاع: $policy',
                    style: const TextStyle(
                      fontSize: 12,
                      color: BrandColors.textMuted,
                    ),
                  ),
                if (onAdd != null)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: TextButton.icon(
                      style: TextButton.styleFrom(
                        padding: EdgeInsets.zero,
                        visualDensity: VisualDensity.compact,
                      ),
                      onPressed: onAdd,
                      icon: const Icon(Icons.add_shopping_cart, size: 18),
                      label: const Text('أضف من هذا المتجر'),
                    ),
                  ),
              ],
            ),
          ),
          // Capped so a long price never squeezes the store details away;
          // the old price wraps under the new one instead.
          ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 130),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                PriceText(
                  minor: offer.priceMinor,
                  wasMinor: offer.compareAtMinor,
                ),
                if (offer.discountPercent case final d?)
                  Container(
                    margin: const EdgeInsets.only(top: 4),
                    padding: const EdgeInsets.symmetric(
                      horizontal: 6,
                      vertical: 2,
                    ),
                    decoration: BoxDecoration(
                      color: const Color(0xFFFEF2F2),
                      borderRadius: BorderRadius.circular(6),
                    ),
                    child: Text(
                      'خصم $d٪',
                      style: const TextStyle(
                        color: BrandColors.danger,
                        fontSize: 12,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
