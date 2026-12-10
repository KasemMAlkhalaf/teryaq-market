import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/api/order_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import 'order_detail_screen.dart';

/// Spec screen 11: the customer's orders, newest first.
class OrdersTab extends StatefulWidget {
  const OrdersTab({super.key, this.active = true});

  /// Reloads each time the tab becomes visible.
  final bool active;

  @override
  State<OrdersTab> createState() => _OrdersTabState();
}

class _OrdersTabState extends State<OrdersTab> {
  List<OrderSummary>? _orders;
  String? _error;
  bool? _signedIn;

  @override
  void didUpdateWidget(OrdersTab old) {
    super.didUpdateWidget(old);
    if (widget.active && !old.active) _load();
  }

  Future<void> _load() async {
    final scope = AppScope.of(context);
    if (!scope.session.signedIn) return;
    try {
      final orders = await scope.api.orders();
      if (mounted) {
        setState(() {
          _orders = orders;
          _error = null;
        });
      }
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    final scope = AppScope.of(context);
    return ListenableBuilder(
      listenable: scope.session,
      builder: (context, _) {
        if (scope.session.signedIn != _signedIn) {
          _signedIn = scope.session.signedIn;
          _orders = null;
          if (_signedIn!) {
            WidgetsBinding.instance.addPostFrameCallback((_) {
              if (mounted) _load();
            });
          }
        }
        return Scaffold(
          appBar: AppBar(title: const Text('طلباتي')),
          body: _body(scope),
        );
      },
    );
  }

  Widget _body(AppScope scope) {
    if (!scope.session.signedIn) {
      return Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Icon(
              Icons.receipt_long_outlined,
              size: 64,
              color: BrandColors.textMuted,
            ),
            const SizedBox(height: 12),
            const Text(
              'سجّل دخولك لترى طلباتك',
              style: TextStyle(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 12),
            FilledButton(
              onPressed: () => ensureSignedIn(context),
              child: const Text('تسجيل الدخول'),
            ),
          ],
        ),
      );
    }
    final orders = _orders;
    if (orders == null) {
      return Center(
        child: _error != null
            ? TextButton(
                onPressed: _load,
                child: Text(
                  '$_error\nإعادة المحاولة',
                  textAlign: TextAlign.center,
                ),
              )
            : const CircularProgressIndicator(),
      );
    }
    if (orders.isEmpty) {
      return const Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Icon(
              Icons.receipt_long_outlined,
              size: 64,
              color: BrandColors.textMuted,
            ),
            SizedBox(height: 12),
            Text(
              'لا توجد طلبات بعد',
              style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
            ),
          ],
        ),
      );
    }
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView.separated(
        padding: const EdgeInsets.all(16),
        itemCount: orders.length,
        separatorBuilder: (_, _) => const SizedBox(height: 10),
        itemBuilder: (context, i) {
          final o = orders[i];
          return Card(
            child: InkWell(
              borderRadius: BorderRadius.circular(16),
              onTap: () async {
                await Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => OrderDetailScreen(number: o.number),
                  ),
                );
                _load();
              },
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Row(
                  children: [
                    ClipRRect(
                      borderRadius: BorderRadius.circular(10),
                      child: SizedBox.square(
                        dimension: 64,
                        child: NetImage(o.imageUrl),
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            o.number,
                            textDirection: TextDirection.ltr,
                            style: const TextStyle(fontWeight: FontWeight.w700),
                          ),
                          Text(
                            '${formatDate(o.placedAt)} · ${o.itemsCount} قطعة${o.storesCount > 1 ? ' من ${o.storesCount} متاجر' : ''}',
                            style: const TextStyle(
                              fontSize: 12,
                              color: BrandColors.textMuted,
                            ),
                          ),
                          const SizedBox(height: 4),
                          StatusChip(status: o.status, label: o.statusLabel),
                        ],
                      ),
                    ),
                    Text(
                      formatSyp(o.totalMinor),
                      style: const TextStyle(fontWeight: FontWeight.w800),
                    ),
                  ],
                ),
              ),
            ),
          );
        },
      ),
    );
  }
}

class StatusChip extends StatelessWidget {
  const StatusChip({super.key, required this.status, required this.label});

  final String status;
  final String label;

  @override
  Widget build(BuildContext context) {
    final (bg, fg) = switch (status) {
      'cancelled' => (const Color(0xFFFEF2F2), BrandColors.danger),
      'delivered' ||
      'completed' => (const Color(0xFFECFDF5), BrandColors.primary),
      _ => (const Color(0xFFFFFBEB), const Color(0xFFB45309)),
    };
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(
        label,
        style: TextStyle(color: fg, fontSize: 12, fontWeight: FontWeight.w700),
      ),
    );
  }
}
