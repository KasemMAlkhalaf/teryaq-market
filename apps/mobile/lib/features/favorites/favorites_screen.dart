import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import '../catalog/product_screen.dart';

/// The customer's saved products, newest first.
class FavoritesScreen extends StatefulWidget {
  const FavoritesScreen({super.key});

  @override
  State<FavoritesScreen> createState() => _FavoritesScreenState();
}

class _FavoritesScreenState extends State<FavoritesScreen> {
  Future<List<ProductSummary>>? _items;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _items ??= AppScope.of(context).api.favorites();
  }

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('المفضلة')),
      body: ListenableBuilder(
        listenable: scope.shop,
        builder: (context, _) => FutureBuilder(
          future: _items,
          builder: (context, snapshot) {
            if (snapshot.hasError) {
              final e = snapshot.error;
              return Center(
                child: Text(
                  e is ApiException ? e.message : 'تعذّر التحميل.',
                  style: const TextStyle(color: BrandColors.danger),
                ),
              );
            }
            final items = snapshot.data;
            if (items == null) {
              return const Center(child: CircularProgressIndicator());
            }
            // Hearts removed on other screens disappear here too.
            final saved = items
                .where((p) => scope.shop.isFavorite(p.id))
                .toList();
            if (saved.isEmpty) {
              return const Center(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Icon(
                      Icons.favorite_border,
                      size: 64,
                      color: BrandColors.textMuted,
                    ),
                    SizedBox(height: 12),
                    Text(
                      'لا توجد منتجات في المفضلة',
                      style: TextStyle(fontWeight: FontWeight.w700),
                    ),
                  ],
                ),
              );
            }
            return GridView.builder(
              padding: const EdgeInsets.all(16),
              gridDelegate: productGridDelegate,
              itemCount: saved.length,
              itemBuilder: (context, i) => ProductCard(
                product: saved[i],
                onTap: () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) =>
                        ProductScreen(api: scope.api, slug: saved[i].slug),
                  ),
                ),
              ),
            );
          },
        ),
      ),
    );
  }
}
