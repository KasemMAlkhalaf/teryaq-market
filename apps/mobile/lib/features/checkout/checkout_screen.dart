import 'dart:math';

import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/api/order_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../addresses/addresses_screen.dart';
import '../catalog/catalog_widgets.dart';
import '../orders/order_detail_screen.dart';

/// Spec screen 10: address, delivery per store, order summary, payment
/// method, coupon, final confirmation.
class CheckoutScreen extends StatefulWidget {
  const CheckoutScreen({super.key});

  @override
  State<CheckoutScreen> createState() => _CheckoutScreenState();
}

class _CheckoutScreenState extends State<CheckoutScreen> {
  /// One key for this checkout: pressing "confirm" twice, or retrying after
  /// a network error, can never place two orders.
  final String _key = _newKey();
  final _coupon = TextEditingController();
  final _notes = TextEditingController();
  CheckoutPreview? _preview;
  int? _addressId;
  String? _appliedCoupon;
  String _payment = 'cod';
  String? _error;
  bool _loading = true;
  bool _placing = false;

  static String _newKey() {
    final r = Random.secure();
    return 'app-${List.generate(24, (_) => r.nextInt(36).toRadixString(36)).join()}';
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_preview == null && _loading) _load();
  }

  @override
  void dispose() {
    _coupon.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final p = await AppScope.of(context).api
          .checkoutPreview(addressId: _addressId, coupon: _appliedCoupon);
      if (!mounted) return;
      setState(() {
        _preview = p;
        _addressId ??= p.address?.id;
        if (p.paymentMethods.isNotEmpty &&
            !p.paymentMethods.any((m) => m.$1 == _payment)) {
          _payment = p.paymentMethods.first.$1;
        }
      });
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _pickAddress() async {
    final picked = await Navigator.of(context).push<Address>(
      MaterialPageRoute(
        builder: (_) => AddressesScreen(picking: true, selectedId: _addressId),
      ),
    );
    if (picked != null) {
      _addressId = picked.id;
      await _load();
    }
  }

  Future<void> _applyCoupon() async {
    final code = _coupon.text.trim();
    _appliedCoupon = code.isEmpty ? null : code;
    await _load();
  }

  Future<void> _place() async {
    final p = _preview;
    final address = _addressId;
    if (p == null || address == null) return;
    setState(() => _placing = true);
    try {
      final scope = AppScope.of(context);
      final order = await scope.api.placeOrder(
        idempotencyKey: _key,
        addressId: address,
        paymentMethod: _payment,
        coupon: _appliedCoupon,
        notes: _notes.text.trim().isEmpty ? null : _notes.text.trim(),
        expectedTotalMinor: p.totals.totalMinor,
      );
      scope.shop.updateCart(await scope.api.cart());
      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute<void>(
          builder: (_) =>
              OrderDetailScreen(number: order.summary.number, justPlaced: true),
        ),
      );
    } on ApiException catch (e) {
      if (!mounted) return;
      showMessage(context, e.message);
      // Prices or stock changed: show the new totals to confirm again.
      if (e.code == 'totals_changed' ||
          e.code == 'cart_changed' ||
          e.code == 'coupon_invalid') {
        await _load();
      }
    } finally {
      if (mounted) setState(() => _placing = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final p = _preview;
    return Scaffold(
      appBar: AppBar(title: const Text('إتمام الطلب')),
      body: p == null
          ? Center(
              child: _error != null
                  ? Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          _error!,
                          style: const TextStyle(color: BrandColors.danger),
                        ),
                        TextButton(
                          onPressed: _load,
                          child: const Text('إعادة المحاولة'),
                        ),
                      ],
                    )
                  : const CircularProgressIndicator(),
            )
          : Stack(
              children: [
                ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    _section('عنوان التوصيل', [
                      if (p.address case final a?)
                        ListTile(
                          contentPadding: EdgeInsets.zero,
                          leading: const Icon(
                            Icons.location_on,
                            color: BrandColors.primary,
                          ),
                          title: Text(
                            a.label ?? a.recipientName,
                            style: const TextStyle(fontWeight: FontWeight.w700),
                          ),
                          subtitle: Text(
                            '${a.oneLine}\n${a.recipientName} · ${a.phone}',
                          ),
                          isThreeLine: true,
                          trailing: TextButton(
                            onPressed: _pickAddress,
                            child: const Text('تغيير'),
                          ),
                        )
                      else
                        OutlinedButton.icon(
                          onPressed: _pickAddress,
                          icon: const Icon(Icons.add_location_alt_outlined),
                          label: const Text('أضف عنوان التوصيل'),
                        ),
                    ]),
                    if (p.problemCount > 0)
                      Container(
                        margin: const EdgeInsets.only(bottom: 12),
                        padding: const EdgeInsets.all(12),
                        decoration: BoxDecoration(
                          color: const Color(0xFFFEF2F2),
                          borderRadius: BorderRadius.circular(12),
                        ),
                        child: const Text(
                          'بعض منتجات السلة لم تعد متوفرة بالكمية المطلوبة. ارجع للسلة وعدّلها.',
                          style: TextStyle(color: BrandColors.danger),
                        ),
                      ),
                    for (final (i, g) in p.groups.indexed)
                      _group(i + 1, p.groups.length, g),
                    _section('كود الخصم', [
                      Row(
                        children: [
                          Expanded(
                            child: TextField(
                              controller: _coupon,
                              textCapitalization: TextCapitalization.characters,
                              textDirection: TextDirection.ltr,
                              decoration: InputDecoration(
                                hintText: 'مثال: DEMO10',
                                errorText: p.couponError,
                                border: const OutlineInputBorder(),
                                isDense: true,
                              ),
                            ),
                          ),
                          const SizedBox(width: 8),
                          FilledButton.tonal(
                            onPressed: _loading ? null : _applyCoupon,
                            child: const Text('تطبيق'),
                          ),
                        ],
                      ),
                      if (p.couponCode case final code?)
                        Padding(
                          padding: const EdgeInsets.only(top: 6),
                          child: Text(
                            'تم تطبيق $code: وفّرت ${formatSyp(p.totals.discountMinor)}',
                            style: const TextStyle(
                              color: BrandColors.accent,
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                    ]),
                    _section('طريقة الدفع', [
                      RadioGroup<String>(
                        groupValue: _payment,
                        onChanged: (v) =>
                            setState(() => _payment = v ?? _payment),
                        child: Column(
                          children: [
                            for (final (method, label) in p.paymentMethods)
                              RadioListTile<String>(
                                contentPadding: EdgeInsets.zero,
                                value: method,
                                title: Text(label),
                                secondary: const Icon(Icons.payments_outlined),
                              ),
                          ],
                        ),
                      ),
                    ]),
                    _section('ملاحظات للمتجر (اختياري)', [
                      TextField(
                        controller: _notes,
                        maxLines: 2,
                        maxLength: 500,
                        decoration: const InputDecoration(
                          border: OutlineInputBorder(),
                          hintText: 'مثال: اتصلوا قبل الوصول',
                        ),
                      ),
                    ]),
                    _section('الملخص', [
                      _row('المنتجات', formatSyp(p.totals.subtotalMinor)),
                      if (p.totals.discountMinor > 0)
                        _row(
                          'الخصم',
                          '− ${formatSyp(p.totals.discountMinor)}',
                          color: BrandColors.accent,
                        ),
                      _row(
                        'التوصيل',
                        p.totals.shippingMinor == 0
                            ? 'مجاني'
                            : formatSyp(p.totals.shippingMinor),
                      ),
                      const Divider(),
                      _row(
                        'المجموع',
                        formatSyp(p.totals.totalMinor),
                        bold: true,
                      ),
                    ]),
                    const SizedBox(height: 80),
                  ],
                ),
                if (_loading) const LinearProgressIndicator(),
              ],
            ),
      bottomNavigationBar: p == null
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: FilledButton(
                  style: FilledButton.styleFrom(
                    minimumSize: const Size.fromHeight(52),
                  ),
                  onPressed: p.canPlace && !_placing && !_loading
                      ? _place
                      : null,
                  child: _placing
                      ? const SizedBox.square(
                          dimension: 22,
                          child: CircularProgressIndicator(
                            strokeWidth: 2.5,
                            color: Colors.white,
                          ),
                        )
                      : Text('تأكيد الطلب · ${formatSyp(p.totals.totalMinor)}'),
                ),
              ),
            ),
    );
  }

  Widget _group(int index, int count, CheckoutGroup g) => _section(
    count > 1
        ? 'الشحنة $index من $count · ${g.storeName}'
        : 'من ${g.storeName}',
    [
      for (final l in g.lines)
        Padding(
          padding: const EdgeInsets.only(bottom: 8),
          child: Row(
            children: [
              ClipRRect(
                borderRadius: BorderRadius.circular(8),
                child: SizedBox.square(
                  dimension: 48,
                  child: NetImage(l.imageUrl),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  '${l.name}${l.variantTitle != null ? ' · ${l.variantTitle}' : ''} × ${l.quantity}',
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              Text(
                formatSyp(l.unitPriceMinor * l.quantity),
                style: const TextStyle(fontWeight: FontWeight.w600),
              ),
            ],
          ),
        ),
      Row(
        children: [
          const Icon(
            Icons.local_shipping_outlined,
            size: 18,
            color: BrandColors.textMuted,
          ),
          const SizedBox(width: 6),
          Expanded(
            child: Text(
              [
                g.shippingMinor == 0
                    ? 'توصيل مجاني'
                    : 'التوصيل ${formatSyp(g.shippingMinor)}',
                if (g.estimatedDelivery case final d?)
                  'يصل حوالي ${formatDate(d)}',
              ].join(' · '),
              style: const TextStyle(
                fontSize: 13,
                color: BrandColors.textMuted,
              ),
            ),
          ),
        ],
      ),
    ],
  );

  Widget _section(String title, List<Widget> children) => Card(
    margin: const EdgeInsets.only(bottom: 12),
    child: Padding(
      padding: const EdgeInsets.all(14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(title, style: const TextStyle(fontWeight: FontWeight.w800)),
          const SizedBox(height: 8),
          ...children,
        ],
      ),
    ),
  );

  Widget _row(String label, String value, {bool bold = false, Color? color}) =>
      Padding(
        padding: const EdgeInsets.symmetric(vertical: 3),
        child: Row(
          children: [
            Expanded(
              child: Text(
                label,
                style: TextStyle(
                  fontWeight: bold ? FontWeight.w800 : FontWeight.w500,
                ),
              ),
            ),
            Text(
              value,
              style: TextStyle(
                fontWeight: bold ? FontWeight.w800 : FontWeight.w600,
                fontSize: bold ? 18 : 14,
                color: color ?? (bold ? BrandColors.primaryDark : null),
              ),
            ),
          ],
        ),
      );
}
