import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/theme.dart';
import 'catalog_widgets.dart';
import 'category_screen.dart';

/// Screen 5 of the spec: the top-level categories as a grid.
class CategoriesScreen extends StatefulWidget {
  const CategoriesScreen({super.key, required this.api, this.asTab = false});

  final ApiClient api;

  /// Shown as a bottom-navigation tab (no back button).
  final bool asTab;

  @override
  State<CategoriesScreen> createState() => _CategoriesScreenState();
}

class _CategoriesScreenState extends State<CategoriesScreen> {
  late Future<List<CategoryNode>> _tree = widget.api.categories();

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('الأقسام'),
        automaticallyImplyLeading: !widget.asTab,
      ),
      body: FutureBuilder(
        future: _tree,
        builder: (context, snapshot) {
          if (snapshot.hasError) {
            return _Retry(
              message: '${snapshot.error}',
              onRetry: () => setState(() {
                _tree = widget.api.categories();
              }),
            );
          }
          final roots = snapshot.data;
          if (roots == null) {
            return const Center(child: CircularProgressIndicator());
          }
          return GridView.builder(
            padding: const EdgeInsets.all(16),
            gridDelegate: const SliverGridDelegateWithMaxCrossAxisExtent(
              maxCrossAxisExtent: 180,
              mainAxisSpacing: 12,
              crossAxisSpacing: 12,
              // Tall enough for a two-line Arabic name in Cairo on a phone.
              mainAxisExtent: 150,
            ),
            itemCount: roots.length,
            itemBuilder: (context, i) => _CategoryTile(
              category: roots[i],
              onTap: () => Navigator.of(context).push(
                MaterialPageRoute<void>(
                  builder: (_) =>
                      CategoryScreen(api: widget.api, category: roots[i]),
                ),
              ),
            ),
          );
        },
      ),
    );
  }
}

class _CategoryTile extends StatelessWidget {
  const _CategoryTile({required this.category, required this.onTap});

  final CategoryNode category;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Card(
    clipBehavior: Clip.antiAlias,
    child: InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            CircleAvatar(
              radius: 28,
              backgroundColor: const Color(0xFFECFDF5),
              child: Icon(
                categoryIcon(category.icon),
                color: BrandColors.primary,
                size: 30,
              ),
            ),
            const SizedBox(height: 10),
            Text(
              category.nameAr,
              textAlign: TextAlign.center,
              maxLines: 2,
              style: const TextStyle(fontWeight: FontWeight.w700),
            ),
          ],
        ),
      ),
    ),
  );
}

class _Retry extends StatelessWidget {
  const _Retry({required this.message, required this.onRetry});

  final String message;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) => Center(
    child: Padding(
      padding: const EdgeInsets.all(24),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(
            message,
            textAlign: TextAlign.center,
            style: const TextStyle(color: BrandColors.danger),
          ),
          const SizedBox(height: 12),
          FilledButton(onPressed: onRetry, child: const Text('إعادة المحاولة')),
        ],
      ),
    ),
  );
}
