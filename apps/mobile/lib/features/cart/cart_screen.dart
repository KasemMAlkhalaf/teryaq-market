import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/api/shop_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import '../catalog/product_screen.dart';
import '../checkout/checkout_screen.dart';

/// Spec screen 9: items from several stores (grouped by store), quantities,
/// removal, totals, and what changed since items were added (price, stock).
/// Checkout comes with Phase 5.
class CartScreen extends StatefulWidget {
  const CartScreen({super.key, this.active = true, this.onShop});

  /// Reloads each time the tab becomes visible.
  final bool active;
  final VoidCallback? onShop;

  @override
  State<CartScreen> createState() => _CartScreenState();
}

class _CartScreenState extends State<CartScreen> {
  CartView? _cart;
  String? _error;
  bool _busy = false;
  bool? _signedIn;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _reloadIfNeeded();
  }

  @override
  void didUpdateWidget(CartScreen old) {
    super.didUpdateWidget(old);
    if (widget.active && !old.active) _load();
  }

  void _reloadIfNeeded() {
    final signedIn = AppScope.of(context).session.signedIn;
    if (signedIn != _signedIn) {
      _signedIn = signedIn;
      if (signedIn) {
        // Never setState while building: load right after this frame.
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) _load();
        });
      } else {
        _cart = null;
      }
    }
  }

  Future<void> _load() => _apply(() => AppScope.of(context).api.cart());

  Future<void> _apply(Future<CartView> Function() call) async {
    if (!AppScope.of(context).session.signedIn) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final cart = AppScope.of(context).shop.updateCart(await call());
      if (mounted) setState(() => _cart = cart);
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _error = e.message);
        showMessage(context, e.message);
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    return ListenableBuilder(
      listenable: scope.session,
      builder: (context, _) {
        _reloadIfNeeded();
        return Scaffold(
          appBar: AppBar(title: const Text('السلة')),
          body: !scope.session.signedIn ? _signInPrompt() : _content(),
          bottomNavigationBar: _cart == null || _cart!.isEmpty
              ? null
              : _summary(_cart!),
        );
      },
    );
  }

  Widget _signInPrompt() => Center(
    child: Padding(
      padding: const EdgeInsets.all(32),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(
            Icons.shopping_cart_outlined,
            size: 64,
            color: BrandColors.textMuted,
          ),
          const SizedBox(height: 12),
          const Text(
            'سجّل دخولك لترى سلتك',
            style: TextStyle(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 12),
          FilledButton(
            onPressed: () => ensureSignedIn(context),
            child: const Text('تسجيل الدخول'),
          ),
        ],
      ),
    ),
  );

  Widget _content() {
    final cart = _cart;
    if (cart == null) {
      return _error != null
          ? Center(
              child: TextButton(
                onPressed: _load,
                child: Text(
                  '$_error\nإعادة المحاولة',
                  textAlign: TextAlign.center,
                ),
              ),
            )
          : const Center(child: CircularProgressIndicator());
    }
    if (cart.isEmpty) {
      return Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(
              Icons.remove_shopping_cart_outlined,
              size: 64,
              color: BrandColors.textMuted,
            ),
            const SizedBox(height: 12),
            const Text(
              'سلتك فارغة',
              style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            if (widget.onShop != null)
              FilledButton(
                onPressed: widget.onShop,
                child: const Text('تسوّق الآن'),
              ),
          ],
        ),
      );
    }
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (cart.hasProblems)
            Container(
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: const Color(0xFFFFFBEB),
                borderRadius: BorderRadius.circular(12),
              ),
              child: const Text(
                'تغيّرت بعض الأسعار أو الكميات منذ أضفتها. راجع المنتجات المعلَّمة.',
              ),
            ),
          for (final group in cart.groups) _group(group),
        ],
      ),
    );
  }

  Widget _group(CartGroup group) => Card(
    margin: const EdgeInsets.only(bottom: 12),
    child: Padding(
      padding: const EdgeInsets.all(12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              const Icon(
                Icons.storefront,
                color: BrandColors.primary,
                size: 20,
              ),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  '${group.storeName} · ${group.storeCity}',
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          const Divider(),
          for (final line in group.lines) _line(line),
          Align(
            alignment: AlignmentDirectional.centerEnd,
            child: Text(
              'المجموع من هذا المتجر: ${formatSyp(group.subtotalMinor)}',
              style: const TextStyle(fontWeight: FontWeight.w700),
            ),
          ),
        ],
      ),
    ),
  );

  Widget _line(CartLine line) {
    final problem = line.problem;
    final api = AppScope.of(context).api;
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          InkWell(
            onTap: line.productSlug == null
                ? null
                : () => Navigator.of(context).push(
                    MaterialPageRoute<void>(
                      builder: (_) =>
                          ProductScreen(api: api, slug: line.productSlug!),
                    ),
                  ),
            child: ClipRRect(
              borderRadius: BorderRadius.circular(8),
              child: SizedBox.square(
                dimension: 72,
                child: NetImage(line.imageUrl),
              ),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  line.productName ?? '',
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: const TextStyle(fontWeight: FontWeight.w600),
                ),
                if (line.variantTitle case final v?)
                  Text(
                    v,
                    style: const TextStyle(
                      fontSize: 12,
                      color: BrandColors.textMuted,
                    ),
                  ),
                if (line.unitPriceMinor case final price?)
                  PriceText(minor: price, wasMinor: line.compareAtMinor),
                if (line.priceChangedFrom case final was?)
                  Text(
                    'كان ${formatSyp(was)} عند الإضافة',
                    style: const TextStyle(
                      fontSize: 12,
                      color: Color(0xFFD97706),
                    ),
                  ),
                if (problem != null)
                  Text(
                    problem,
                    style: const TextStyle(
                      fontSize: 12,
                      color: BrandColors.danger,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                Row(
                  children: [
                    _QtyButton(
                      icon: Icons.remove,
                      tooltip: 'إنقاص',
                      onPressed: _busy || line.quantity <= 1
                          ? null
                          : () => _apply(
                              () => api.setCartQuantity(
                                line.id,
                                line.quantity - 1,
                              ),
                            ),
                    ),
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 8),
                      child: Text(
                        '${line.quantity}',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                    ),
                    _QtyButton(
                      icon: Icons.add,
                      tooltip: 'زيادة',
                      onPressed: _busy || line.state != 'ok'
                          ? null
                          : () => _apply(
                              () => api.setCartQuantity(
                                line.id,
                                line.quantity + 1,
                              ),
                            ),
                    ),
                    if (line.state == 'not_enough_stock' &&
                        line.availableQuantity != null &&
                        line.availableQuantity! > 0)
                      TextButton(
                        onPressed: () => _apply(
                          () => api.setCartQuantity(
                            line.id,
                            line.availableQuantity!,
                          ),
                        ),
                        child: Text('اجعلها ${line.availableQuantity}'),
                      ),
                    const Spacer(),
                    IconButton(
                      tooltip: 'حذف',
                      icon: const Icon(
                        Icons.delete_outline,
                        color: BrandColors.danger,
                      ),
                      onPressed: _busy
                          ? null
                          : () => _apply(() => api.removeCartItem(line.id)),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _summary(CartView cart) => SafeArea(
    child: Container(
      padding: const EdgeInsets.all(16),
      decoration: const BoxDecoration(
        color: BrandColors.surface,
        border: Border(top: BorderSide(color: BrandColors.border)),
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  'المجموع (${cart.itemsCount} قطعة)',
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
              Text(
                formatSyp(cart.subtotalMinor),
                style: const TextStyle(
                  fontSize: 18,
                  fontWeight: FontWeight.w800,
                  color: BrandColors.primaryDark,
                ),
              ),
            ],
          ),
          if (cart.savingsMinor > 0)
            Text(
              'وفّرت ${formatSyp(cart.savingsMinor)}',
              style: const TextStyle(
                color: BrandColors.accent,
                fontWeight: FontWeight.w600,
              ),
            ),
          const Text(
            'التوصيل يُحسب عند إتمام الطلب.',
            style: TextStyle(fontSize: 12, color: BrandColors.textMuted),
          ),
          const SizedBox(height: 8),
          FilledButton(
            style: FilledButton.styleFrom(
              minimumSize: const Size.fromHeight(48),
            ),
            onPressed: cart.canCheckout
                ? () async {
                    await Navigator.of(context).push(
                      MaterialPageRoute<void>(
                        builder: (_) => const CheckoutScreen(),
                      ),
                    );
                    // Back from checkout: the cart is empty or changed.
                    if (mounted) _load();
                  }
                : null,
            child: Text(cart.canCheckout ? 'إتمام الطلب' : 'راجع السلة أولاً'),
          ),
        ],
      ),
    ),
  );
}

class _QtyButton extends StatelessWidget {
  const _QtyButton({
    required this.icon,
    required this.tooltip,
    required this.onPressed,
  });

  final IconData icon;
  final String tooltip;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) => IconButton.outlined(
    tooltip: tooltip,
    visualDensity: VisualDensity.compact,
    iconSize: 18,
    onPressed: onPressed,
    icon: Icon(icon),
  );
}
