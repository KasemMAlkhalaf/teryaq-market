import 'package:flutter/material.dart';

import '../../core/scope.dart';
import '../account/account_tab.dart';
import '../cart/cart_screen.dart';
import '../catalog/categories_screen.dart';
import '../home/home_tab.dart';
import '../orders/orders_tab.dart';

/// The app after the splash: five tabs (spec screen 4's bottom navigation).
/// Each tab keeps its state while you switch.
class MainShell extends StatefulWidget {
  const MainShell({super.key, this.healthRefresh});

  final Duration? healthRefresh;

  @override
  State<MainShell> createState() => _MainShellState();
}

class _MainShellState extends State<MainShell> {
  int _tab = 0;

  /// Built on first visit only, so the cart isn't loaded before it's opened.
  final _visited = <int>{0};

  void _go(int tab) => setState(() {
    _tab = tab;
    _visited.add(tab);
  });

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    final tabs = [
      HomeTab(onOpenCategories: () => _go(1)),
      CategoriesScreen(api: scope.api, asTab: true),
      CartScreen(active: _tab == 2, onShop: () => _go(0)),
      OrdersTab(active: _tab == 3),
      AccountTab(healthRefresh: widget.healthRefresh),
    ];

    return Scaffold(
      body: IndexedStack(
        index: _tab,
        children: [
          for (var i = 0; i < tabs.length; i++)
            _visited.contains(i) ? tabs[i] : const SizedBox.shrink(),
        ],
      ),
      bottomNavigationBar: ListenableBuilder(
        listenable: scope.shop,
        builder: (context, _) => NavigationBar(
          selectedIndex: _tab,
          onDestinationSelected: _go,
          destinations: [
            const NavigationDestination(
              icon: Icon(Icons.home_outlined),
              selectedIcon: Icon(Icons.home),
              label: 'الرئيسية',
            ),
            const NavigationDestination(
              icon: Icon(Icons.grid_view_outlined),
              selectedIcon: Icon(Icons.grid_view_rounded),
              label: 'الأقسام',
            ),
            NavigationDestination(
              icon: Badge(
                isLabelVisible: scope.shop.cartCount > 0,
                label: Text('${scope.shop.cartCount}'),
                child: const Icon(Icons.shopping_cart_outlined),
              ),
              selectedIcon: const Icon(Icons.shopping_cart),
              label: 'السلة',
            ),
            const NavigationDestination(
              icon: Icon(Icons.receipt_long_outlined),
              selectedIcon: Icon(Icons.receipt_long),
              label: 'طلباتي',
            ),
            const NavigationDestination(
              icon: Icon(Icons.person_outline),
              selectedIcon: Icon(Icons.person),
              label: 'حسابي',
            ),
          ],
        ),
      ),
    );
  }
}
