import 'package:flutter/material.dart';

import '../../core/api/catalog_models.dart';
import '../../core/theme.dart';

/// Product card grids everywhere (category, search, favorites, home).
const productGridDelegate = SliverGridDelegateWithMaxCrossAxisExtent(
  maxCrossAxisExtent: 220,
  mainAxisSpacing: 12,
  crossAxisSpacing: 12,
  mainAxisExtent: 290,
);

/// Icons the admin can pick for a category (by Material name).
const _icons = <String, IconData>{
  'devices': Icons.devices,
  'smartphone': Icons.smartphone,
  'laptop': Icons.laptop,
  'headphones': Icons.headphones,
  'watch': Icons.watch,
  'checkroom': Icons.checkroom,
  'man': Icons.man,
  'woman': Icons.woman,
  'child_care': Icons.child_care,
  'kitchen': Icons.kitchen,
  'skillet': Icons.soup_kitchen,
  'blender': Icons.blender,
  'spa': Icons.spa,
  'sports_soccer': Icons.sports_soccer,
  'toys': Icons.toys,
  'menu_book': Icons.menu_book,
  'directions_car': Icons.directions_car,
  'local_grocery_store': Icons.local_grocery_store,
  'local_cafe': Icons.local_cafe,
  'chair': Icons.chair,
};

IconData categoryIcon(String? name) => _icons[name] ?? Icons.category_outlined;

/// A network picture with a calm placeholder while loading or when missing.
class NetImage extends StatelessWidget {
  const NetImage(this.url, {super.key, this.fit = BoxFit.cover});

  final String? url;
  final BoxFit fit;

  @override
  Widget build(BuildContext context) {
    const placeholder = ColoredBox(
      color: BrandColors.background,
      child: Center(
        child: Icon(
          Icons.image_outlined,
          color: BrandColors.textMuted,
          size: 36,
        ),
      ),
    );
    final src = url;
    if (src == null) return placeholder;
    return Image.network(
      src,
      fit: fit,
      errorBuilder: (_, _, _) => placeholder,
      loadingBuilder: (_, child, progress) =>
          progress == null ? child : placeholder,
    );
  }
}

/// Price line: current price, and the struck-through previous one.
class PriceText extends StatelessWidget {
  const PriceText({
    super.key,
    required this.minor,
    this.wasMinor,
    this.large = false,
  });

  final int minor;
  final int? wasMinor;
  final bool large;

  @override
  Widget build(BuildContext context) {
    final was = wasMinor;
    return Wrap(
      crossAxisAlignment: WrapCrossAlignment.center,
      spacing: 6,
      children: [
        Text(
          formatSyp(minor),
          style: TextStyle(
            fontWeight: FontWeight.w800,
            fontSize: large ? 22 : 15,
            color: BrandColors.primaryDark,
          ),
        ),
        if (was != null && was > minor)
          Text(
            formatSyp(was),
            style: const TextStyle(
              decoration: TextDecoration.lineThrough,
              color: BrandColors.textMuted,
              fontSize: 12,
            ),
          ),
      ],
    );
  }
}

class ProductCard extends StatelessWidget {
  const ProductCard({super.key, required this.product, required this.onTap});

  final ProductSummary product;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final price = product.minPriceMinor;
    return Card(
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: onTap,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // The picture takes what the text leaves, so the card never
            // overflows its grid cell, whatever the font or price length.
            Expanded(child: NetImage(product.imageUrl)),
            Padding(
              padding: const EdgeInsets.all(10),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  if (product.brandName case final brand?)
                    Text(
                      brand,
                      style: const TextStyle(
                        fontSize: 12,
                        color: BrandColors.textMuted,
                      ),
                    ),
                  Text(
                    product.nameAr,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      fontWeight: FontWeight.w600,
                      height: 1.3,
                    ),
                  ),
                  const SizedBox(height: 6),
                  if (price != null)
                    PriceText(minor: price, wasMinor: product.compareAtMinor)
                  else
                    const Text(
                      'غير متوفر حالياً',
                      style: TextStyle(color: BrandColors.danger, fontSize: 13),
                    ),
                  if (product.offersCount > 1)
                    Text(
                      'من ${product.offersCount} متاجر',
                      style: const TextStyle(
                        fontSize: 12,
                        color: BrandColors.primary,
                      ),
                    ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}
