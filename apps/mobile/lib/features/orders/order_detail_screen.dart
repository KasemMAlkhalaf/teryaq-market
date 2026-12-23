import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../core/api/api_client.dart';
import '../../core/api/catalog_models.dart';
import '../../core/api/order_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../catalog/catalog_widgets.dart';
import 'orders_tab.dart';

const _steps = ['تم الطلب', 'قيد التجهيز', 'في الطريق', 'تم التسليم'];

/// One order: each store's shipment with its tracking steps and history,
/// the address, payment and totals; cancel and "I received it".
class OrderDetailScreen extends StatefulWidget {
  const OrderDetailScreen({
    super.key,
    required this.number,
    this.justPlaced = false,
  });

  final String number;
  final bool justPlaced;

  @override
  State<OrderDetailScreen> createState() => _OrderDetailScreenState();
}

class _OrderDetailScreenState extends State<OrderDetailScreen> {
  OrderDetail? _order;
  String? _error;
  bool _busy = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_order == null && _error == null) _load();
  }

  Future<void> _load() async {
    try {
      final o = await AppScope.of(context).api.order(widget.number);
      if (mounted) setState(() => _order = o);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    }
  }

  Future<void> _act(Future<OrderDetail> Function() call, String done) async {
    setState(() => _busy = true);
    try {
      final o = await call();
      if (!mounted) return;
      setState(() => _order = o);
      showMessage(context, done);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _cancel() async {
    final reason = TextEditingController();
    final yes = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('إلغاء الطلب؟'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            const Text('تُلغى الأجزاء التي لم يبدأ المتجر بتجهيزها.'),
            const SizedBox(height: 8),
            TextField(
              controller: reason,
              decoration: const InputDecoration(labelText: 'السبب (اختياري)'),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('رجوع'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: BrandColors.danger),
            onPressed: () => Navigator.pop(context, true),
            child: const Text('إلغاء الطلب'),
          ),
        ],
      ),
    );
    final text = reason.text.trim();
    reason.dispose();
    if (yes != true || !mounted) return;
    await _act(
      () =>
          AppScope.of(context).api
              .cancelOrder(widget.number, reason: text.isEmpty ? null : text),
      'تم إلغاء الطلب',
    );
  }

  @override
  Widget build(BuildContext context) {
    final o = _order;
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.justPlaced ? 'تم استلام طلبك' : 'تفاصيل الطلب'),
      ),
      body: o == null
          ? Center(
              child: _error != null
                  ? Text(
                      _error!,
                      style: const TextStyle(color: BrandColors.danger),
                    )
                  : const CircularProgressIndicator(),
            )
          : RefreshIndicator(
              onRefresh: _load,
              child: ListView(
                padding: const EdgeInsets.all(16),
                children: [
                  if (widget.justPlaced)
                    Container(
                      margin: const EdgeInsets.only(bottom: 12),
                      padding: const EdgeInsets.all(14),
                      decoration: BoxDecoration(
                        color: const Color(0xFFECFDF5),
                        borderRadius: BorderRadius.circular(14),
                      ),
                      child: const Row(
                        children: [
                          Icon(
                            Icons.check_circle,
                            color: BrandColors.primary,
                            size: 32,
                          ),
                          SizedBox(width: 10),
                          Expanded(
                            child: Text(
                              'شكراً لك! وصل طلبك للمتاجر، وستدفع نقداً عند الاستلام.',
                              style: TextStyle(fontWeight: FontWeight.w700),
                            ),
                          ),
                        ],
                      ),
                    ),
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          o.summary.number,
                          textDirection: TextDirection.ltr,
                          textAlign: TextAlign.start,
                          style: const TextStyle(
                            fontSize: 18,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      StatusChip(
                        status: o.summary.status,
                        label: o.summary.statusLabel,
                      ),
                    ],
                  ),
                  Text(
                    'بتاريخ ${formatDate(o.summary.placedAt)} · ${o.paymentLabel}',
                    style: const TextStyle(color: BrandColors.textMuted),
                  ),
                  const SizedBox(height: 12),
                  if (o.payment case final pay?) _payCard(pay),
                  for (final (i, part) in o.parts.indexed)
                    _part(i + 1, o.parts.length, part),
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(14),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          const Text(
                            'عنوان التوصيل',
                            style: TextStyle(fontWeight: FontWeight.w800),
                          ),
                          const SizedBox(height: 4),
                          Text(
                            [
                              o.address['city'],
                              o.address['area'],
                              o.address['street'],
                              o.address['building'],
                            ].whereType<String>().join('، '),
                          ),
                          Text(
                            '${o.address['recipient_name']} · ${o.address['phone']}',
                            style: const TextStyle(
                              color: BrandColors.textMuted,
                            ),
                          ),
                          const Divider(height: 24),
                          _row('المنتجات', formatSyp(o.totals.subtotalMinor)),
                          if (o.totals.discountMinor > 0)
                            _row(
                              'الخصم${o.couponCode != null ? ' (${o.couponCode})' : ''}',
                              '− ${formatSyp(o.totals.discountMinor)}',
                            ),
                          _row(
                            'التوصيل',
                            o.totals.shippingMinor == 0
                                ? 'مجاني'
                                : formatSyp(o.totals.shippingMinor),
                          ),
                          _row(
                            'المجموع',
                            formatSyp(o.totals.totalMinor),
                            bold: true,
                          ),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 12),
                  if (o.canConfirmReceipt)
                    FilledButton.icon(
                      onPressed: _busy
                          ? null
                          : () => _act(
                              () =>
                                  AppScope.of(context).api
                                      .confirmReceipt(widget.number),
                              'شكراً! تم تأكيد الاستلام',
                            ),
                      icon: const Icon(Icons.inventory_2_outlined),
                      label: const Text('استلمت طلبي'),
                    ),
                  if (o.canCancel)
                    OutlinedButton.icon(
                      style: OutlinedButton.styleFrom(
                        foregroundColor: BrandColors.danger,
                      ),
                      onPressed: _busy ? null : _cancel,
                      icon: const Icon(Icons.cancel_outlined),
                      label: const Text('إلغاء الطلب'),
                    ),
                ],
              ),
            ),
    );
  }

  /// Unpaid Teryaq Bank order: open the bank app on this phone, or scan the
  /// QR code with the bank app on another one. The bank tells us when it's
  /// paid; pull to refresh.
  Widget _payCard(PaymentAction pay) => Padding(
    padding: const EdgeInsets.only(bottom: 12),
    child: Card(
      key: const ValueKey('teryaq-pay'),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            const Text(
              'ادفع بمحفظة ترياق بنك',
              style: TextStyle(fontWeight: FontWeight.w800),
            ),
            const SizedBox(height: 4),
            Text(
              'المبلغ ${formatSyp(pay.amountMinor)}. يبدأ المتجر بتجهيز طلبك بعد الدفع.',
              style: const TextStyle(color: BrandColors.textMuted),
            ),
            const SizedBox(height: 10),
            FilledButton.icon(
              icon: const Icon(Icons.account_balance_wallet_outlined),
              label: const Text('افتح ترياق بنك للدفع'),
              onPressed: () async {
                final opened = await launchUrl(
                  Uri.parse(pay.link),
                  mode: LaunchMode.externalApplication,
                );
                if (!opened && mounted) {
                  showMessage(
                    context,
                    'ثبّت تطبيق ترياق بنك، أو امسح الرمز من هاتف آخر.',
                  );
                }
              },
            ),
            const SizedBox(height: 10),
            Center(
              child: QrImageView(
                data: pay.link,
                size: 160,
                semanticsLabel: 'رمز الدفع بترياق بنك',
              ),
            ),
            // On a computer there's no bank app to open: copy the code and
            // paste it in the bank app's "دفع QR" screen.
            TextButton.icon(
              key: const ValueKey('copy-pay-code'),
              icon: const Icon(Icons.copy, size: 18),
              label: const Text('نسخ رمز الدفع'),
              onPressed: () {
                Clipboard.setData(
                  ClipboardData(text: pay.link.split('/').last),
                );
                showMessage(
                  context,
                  'نُسخ رمز الدفع. الصقه في ترياق بنك ← دفع QR.',
                );
              },
            ),
            TextButton(
              onPressed: _load,
              child: const Text('دفعت؟ حدّث الحالة'),
            ),
          ],
        ),
      ),
    ),
  );

  Widget _part(int index, int count, SellerPart part) => Card(
    margin: const EdgeInsets.only(bottom: 12),
    child: Padding(
      padding: const EdgeInsets.all(14),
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
                  count > 1
                      ? 'الشحنة $index · ${part.storeName}'
                      : part.storeName,
                  style: const TextStyle(fontWeight: FontWeight.w800),
                ),
              ),
              StatusChip(status: part.status, label: part.statusLabel),
            ],
          ),
          const SizedBox(height: 12),
          if (part.step >= 0)
            _Tracker(step: part.step)
          else
            Text(
              'أُلغي${part.cancelReason != null ? ': ${part.cancelReason}' : ''}',
              style: const TextStyle(color: BrandColors.danger),
            ),
          if (part.estimatedDelivery case final d?
              when part.step >= 0 && part.step < 3)
            Padding(
              padding: const EdgeInsets.only(top: 8),
              child: Text(
                'الوصول المتوقع: ${formatDate(d)}',
                style: const TextStyle(color: BrandColors.textMuted),
              ),
            ),
          const Divider(height: 24),
          for (final l in part.lines)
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
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          l.name,
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                        ),
                        Text(
                          '${l.variantTitle != null ? '${l.variantTitle} · ' : ''}× ${l.quantity - l.cancelledQuantity}',
                          style: const TextStyle(
                            fontSize: 12,
                            color: BrandColors.textMuted,
                          ),
                        ),
                        if (l.cancelledQuantity > 0)
                          Text(
                            'أُلغي منها ${l.cancelledQuantity}',
                            style: const TextStyle(
                              fontSize: 12,
                              color: BrandColors.danger,
                            ),
                          ),
                      ],
                    ),
                  ),
                  Text(
                    formatSyp(
                      l.unitPriceMinor * (l.quantity - l.cancelledQuantity),
                    ),
                  ),
                ],
              ),
            ),
          ExpansionTile(
            tilePadding: EdgeInsets.zero,
            title: const Text('سجل الحالة', style: TextStyle(fontSize: 14)),
            children: [
              for (final h in part.history.reversed)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  leading: const Icon(
                    Icons.circle,
                    size: 10,
                    color: BrandColors.primary,
                  ),
                  title: Text(h.label),
                  subtitle: h.note == null ? null : Text(h.note!),
                  trailing: Text(
                    '${formatDate(h.at)} ${h.at.hour.toString().padLeft(2, '0')}:${h.at.minute.toString().padLeft(2, '0')}',
                    style: const TextStyle(fontSize: 11),
                  ),
                ),
            ],
          ),
        ],
      ),
    ),
  );

  Widget _row(String label, String value, {bool bold = false}) => Padding(
    padding: const EdgeInsets.symmetric(vertical: 2),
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
          ),
        ),
      ],
    ),
  );
}

/// The four steps a shipment goes through, the reached ones in green.
class _Tracker extends StatelessWidget {
  const _Tracker({required this.step});

  final int step;

  @override
  Widget build(BuildContext context) => Row(
    children: [
      for (var i = 0; i < _steps.length; i++) ...[
        Expanded(
          child: Column(
            children: [
              Icon(
                i <= step ? Icons.check_circle : Icons.radio_button_unchecked,
                color: i <= step ? BrandColors.primary : BrandColors.border,
                semanticLabel: i <= step ? 'تم' : 'لم يتم بعد',
              ),
              const SizedBox(height: 4),
              Text(
                _steps[i],
                textAlign: TextAlign.center,
                style: TextStyle(
                  fontSize: 11,
                  fontWeight: i == step ? FontWeight.w800 : FontWeight.w500,
                  color: i <= step ? BrandColors.text : BrandColors.textMuted,
                ),
              ),
            ],
          ),
        ),
      ],
    ],
  );
}
