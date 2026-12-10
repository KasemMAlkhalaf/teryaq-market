import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/api/order_models.dart';
import '../../core/scope.dart';
import '../../core/theme.dart';
import '../auth/auth_widgets.dart';

/// The address book. With [picking], tapping an address returns it (checkout).
class AddressesScreen extends StatefulWidget {
  const AddressesScreen({super.key, this.picking = false, this.selectedId});

  final bool picking;
  final int? selectedId;

  @override
  State<AddressesScreen> createState() => _AddressesScreenState();
}

class _AddressesScreenState extends State<AddressesScreen> {
  List<Address>? _items;
  String? _error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_items == null && _error == null) _load();
  }

  Future<void> _load() async {
    try {
      final items = await AppScope.of(context).api.addresses();
      if (mounted) setState(() => _items = items);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    }
  }

  Future<void> _edit([Address? address]) async {
    final saved = await showModalBottomSheet<Address>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => AddressForm(address: address),
    );
    if (saved == null) return;
    await _load();
    if (widget.picking && mounted && address == null) {
      Navigator.of(context).pop(saved);
    }
  }

  Future<void> _delete(Address a) async {
    final yes = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('حذف العنوان؟'),
        content: Text(a.oneLine),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('إلغاء'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('حذف'),
          ),
        ],
      ),
    );
    if (yes != true || !mounted) return;
    try {
      await AppScope.of(context).api.deleteAddress(a.id);
      await _load();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message);
    }
  }

  @override
  Widget build(BuildContext context) {
    final items = _items;
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.picking ? 'اختر عنوان التوصيل' : 'عناويني'),
      ),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: () => _edit(),
        icon: const Icon(Icons.add_location_alt_outlined),
        label: const Text('عنوان جديد'),
      ),
      body: items == null
          ? Center(
              child: _error != null
                  ? Text(
                      _error!,
                      style: const TextStyle(color: BrandColors.danger),
                    )
                  : const CircularProgressIndicator(),
            )
          : items.isEmpty
          ? const Center(
              child: Padding(
                padding: EdgeInsets.all(32),
                child: Text(
                  'لا توجد عناوين بعد. أضف عنواناً ليصلك الطلب.',
                  textAlign: TextAlign.center,
                ),
              ),
            )
          : ListView(
              padding: const EdgeInsets.fromLTRB(16, 16, 16, 96),
              children: [
                for (final a in items)
                  Card(
                    margin: const EdgeInsets.only(bottom: 10),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(16),
                      side: BorderSide(
                        color: a.id == widget.selectedId
                            ? BrandColors.primary
                            : BrandColors.border,
                        width: a.id == widget.selectedId ? 2 : 1,
                      ),
                    ),
                    child: ListTile(
                      leading: Icon(
                        a.isDefault ? Icons.home : Icons.location_on_outlined,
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
                      onTap: widget.picking
                          ? () => Navigator.of(context).pop(a)
                          : () => _edit(a),
                      trailing: widget.picking
                          ? null
                          : IconButton(
                              tooltip: 'حذف',
                              icon: const Icon(
                                Icons.delete_outline,
                                color: BrandColors.danger,
                              ),
                              onPressed: () => _delete(a),
                            ),
                    ),
                  ),
              ],
            ),
    );
  }
}

class AddressForm extends StatefulWidget {
  const AddressForm({super.key, this.address});

  final Address? address;

  @override
  State<AddressForm> createState() => _AddressFormState();
}

class _AddressFormState extends State<AddressForm> {
  late final _label = TextEditingController(text: widget.address?.label);
  late final _name = TextEditingController(text: widget.address?.recipientName);
  late final _phone = TextEditingController(text: widget.address?.phone);
  late final _city = TextEditingController(text: widget.address?.city);
  late final _area = TextEditingController(text: widget.address?.area);
  late final _street = TextEditingController(text: widget.address?.street);
  late final _details = TextEditingController(text: widget.address?.details);
  late bool _default = widget.address?.isDefault ?? false;
  FormErrors _errors = FormErrors();
  bool _busy = false;

  bool _prefilled = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (widget.address == null && !_prefilled) {
      _prefilled = true;
      // Most orders go to the customer themselves.
      final user = AppScope.of(context).session.user;
      _name.text = user?.name ?? '';
      _phone.text = user?.localPhone ?? '';
    }
  }

  @override
  void dispose() {
    for (final c in [_label, _name, _phone, _city, _area, _street, _details]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _save() async {
    setState(() {
      _busy = true;
      _errors = FormErrors();
    });
    try {
      final saved = await AppScope.of(context).api.saveAddress({
        'label': _label.text.trim(),
        'recipient_name': _name.text.trim(),
        'phone': _phone.text.trim(),
        'city': _city.text.trim(),
        'area': _area.text.trim(),
        'street': _street.text.trim(),
        'details': _details.text.trim(),
        'is_default': _default,
      }, id: widget.address?.id);
      if (mounted) Navigator.of(context).pop(saved);
    } on ApiException catch (e) {
      if (mounted) setState(() => _errors = FormErrors(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Widget _field(
    TextEditingController c,
    String label,
    String key, {
    TextInputType? type,
  }) => Padding(
    padding: const EdgeInsets.only(bottom: 10),
    child: TextField(
      controller: c,
      keyboardType: type,
      decoration: fieldDecoration(label, error: _errors.field(key)),
    ),
  );

  @override
  Widget build(BuildContext context) => Padding(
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
          Text(
            widget.address == null ? 'عنوان جديد' : 'تعديل العنوان',
            style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w800),
          ),
          const SizedBox(height: 12),
          if (_errors.general case final m?) MessageBox(m),
          _field(_label, 'اسم العنوان (البيت، الشغل)', 'label'),
          _field(_name, 'اسم المستلم', 'recipient_name'),
          _field(
            _phone,
            'رقم موبايل المستلم',
            'phone',
            type: TextInputType.phone,
          ),
          Row(
            children: [
              Expanded(child: _field(_city, 'المدينة', 'city')),
              const SizedBox(width: 10),
              Expanded(child: _field(_area, 'المنطقة', 'area')),
            ],
          ),
          _field(_street, 'الشارع والبناء', 'street'),
          _field(_details, 'تفاصيل (الطابق، علامة مميزة)', 'details'),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('العنوان الافتراضي'),
            value: _default,
            onChanged: (v) => setState(() => _default = v),
          ),
          PrimaryButton(label: 'حفظ العنوان', loading: _busy, onPressed: _save),
        ],
      ),
    ),
  );
}
