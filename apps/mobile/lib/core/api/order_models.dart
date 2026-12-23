/// Addresses, checkout and orders (docs/api/openapi.yaml). Money in minor units.
library;

class Address {
  const Address({
    required this.id,
    this.label,
    required this.recipientName,
    required this.phone,
    required this.city,
    required this.area,
    this.street,
    this.building,
    this.details,
    this.isDefault = false,
    this.oneLine = '',
  });

  factory Address.fromJson(Map<String, dynamic> json) => Address(
    id: json['id'] as int,
    label: json['label'] as String?,
    recipientName: json['recipient_name'] as String,
    phone: json['phone'] as String,
    city: json['city'] as String,
    area: json['area'] as String,
    street: json['street'] as String?,
    building: json['building'] as String?,
    details: json['details'] as String?,
    isDefault: json['is_default'] as bool? ?? false,
    oneLine: json['one_line'] as String? ?? '${json['city']}، ${json['area']}',
  );

  final int id;
  final String? label;
  final String recipientName;
  final String phone;
  final String city;
  final String area;
  final String? street;
  final String? building;
  final String? details;
  final bool isDefault;
  final String oneLine;
}

class CheckoutLine {
  const CheckoutLine({
    required this.name,
    this.variantTitle,
    this.imageUrl,
    required this.unitPriceMinor,
    required this.quantity,
  });

  factory CheckoutLine.fromJson(Map<String, dynamic> json) => CheckoutLine(
    name: json['name_ar'] as String,
    variantTitle: json['variant_title'] as String?,
    imageUrl: json['image_url'] as String?,
    unitPriceMinor: json['unit_price_minor'] as int,
    quantity: json['quantity'] as int,
  );

  final String name;
  final String? variantTitle;
  final String? imageUrl;
  final int unitPriceMinor;
  final int quantity;
}

class CheckoutGroup {
  const CheckoutGroup({
    required this.storeName,
    required this.storeCity,
    required this.lines,
    required this.subtotalMinor,
    required this.shippingMinor,
    required this.discountMinor,
    required this.totalMinor,
    this.estimatedDelivery,
  });

  factory CheckoutGroup.fromJson(Map<String, dynamic> json) {
    final store = json['store'] as Map<String, dynamic>;
    return CheckoutGroup(
      storeName: store['name'] as String,
      storeCity: store['city'] as String? ?? '',
      lines: [
        for (final l in json['items'] as List)
          CheckoutLine.fromJson(l as Map<String, dynamic>),
      ],
      subtotalMinor: json['subtotal_minor'] as int,
      shippingMinor: json['shipping_minor'] as int,
      discountMinor: json['discount_minor'] as int,
      totalMinor: json['total_minor'] as int,
      estimatedDelivery: DateTime.tryParse(
        json['estimated_delivery_date'] as String? ?? '',
      ),
    );
  }

  final String storeName;
  final String storeCity;
  final List<CheckoutLine> lines;
  final int subtotalMinor;
  final int shippingMinor;
  final int discountMinor;
  final int totalMinor;
  final DateTime? estimatedDelivery;
}

class Totals {
  const Totals({
    required this.subtotalMinor,
    required this.discountMinor,
    required this.shippingMinor,
    required this.totalMinor,
  });

  factory Totals.fromJson(Map<String, dynamic> json) => Totals(
    subtotalMinor: json['subtotal_minor'] as int? ?? 0,
    discountMinor: json['discount_minor'] as int? ?? 0,
    shippingMinor: json['shipping_minor'] as int? ?? 0,
    totalMinor: json['total_minor'] as int? ?? 0,
  );

  final int subtotalMinor;
  final int discountMinor;
  final int shippingMinor;
  final int totalMinor;
}

class CheckoutPreview {
  const CheckoutPreview({
    this.address,
    this.groups = const [],
    required this.totals,
    this.couponCode,
    this.couponError,
    this.problemCount = 0,
    this.paymentMethods = const [],
    this.canPlace = false,
  });

  factory CheckoutPreview.fromJson(
    Map<String, dynamic> json,
  ) => CheckoutPreview(
    address: json['address'] == null
        ? null
        : Address.fromJson(json['address'] as Map<String, dynamic>),
    groups: [
      for (final g in json['groups'] as List)
        CheckoutGroup.fromJson(g as Map<String, dynamic>),
    ],
    totals: Totals.fromJson(json['totals'] as Map<String, dynamic>),
    couponCode: (json['coupon'] as Map<String, dynamic>?)?['code'] as String?,
    couponError: json['coupon_error'] as String?,
    problemCount: (json['problems'] as List?)?.length ?? 0,
    paymentMethods: [
      for (final p in json['payment_methods'] as List? ?? const [])
        ((p as Map<String, dynamic>)['method'] as String, p['label'] as String),
    ],
    canPlace: json['can_place'] as bool? ?? false,
  );

  final Address? address;
  final List<CheckoutGroup> groups;
  final Totals totals;
  final String? couponCode;
  final String? couponError;
  final int problemCount;

  /// (method, label)
  final List<(String, String)> paymentMethods;
  final bool canPlace;
}

class OrderSummary {
  const OrderSummary({
    required this.number,
    required this.status,
    required this.statusLabel,
    required this.placedAt,
    required this.totalMinor,
    required this.itemsCount,
    required this.storesCount,
    this.imageUrl,
  });

  factory OrderSummary.fromJson(Map<String, dynamic> json) => OrderSummary(
    number: json['number'] as String,
    status: json['status'] as String,
    statusLabel: json['status_label'] as String,
    placedAt: DateTime.parse(json['placed_at'] as String).toLocal(),
    totalMinor: json['total_minor'] as int,
    itemsCount: json['items_count'] as int? ?? 0,
    storesCount: json['stores_count'] as int? ?? 1,
    imageUrl: json['image_url'] as String?,
  );

  final String number;
  final String status;
  final String statusLabel;
  final DateTime placedAt;
  final int totalMinor;
  final int itemsCount;
  final int storesCount;
  final String? imageUrl;
}

class OrderLine {
  const OrderLine({
    required this.name,
    this.variantTitle,
    this.imageUrl,
    required this.unitPriceMinor,
    required this.quantity,
    this.cancelledQuantity = 0,
  });

  factory OrderLine.fromJson(Map<String, dynamic> json) => OrderLine(
    name: json['name_ar'] as String,
    variantTitle: json['variant_title'] as String?,
    imageUrl: json['image_url'] as String?,
    unitPriceMinor: json['unit_price_minor'] as int,
    quantity: json['quantity'] as int,
    cancelledQuantity: json['cancelled_quantity'] as int? ?? 0,
  );

  final String name;
  final String? variantTitle;
  final String? imageUrl;
  final int unitPriceMinor;
  final int quantity;
  final int cancelledQuantity;
}

class TimelineEntry {
  const TimelineEntry({required this.label, required this.at, this.note});

  factory TimelineEntry.fromJson(Map<String, dynamic> json) => TimelineEntry(
    label: json['status_label'] as String,
    at: DateTime.parse(json['at'] as String).toLocal(),
    note: json['note'] as String?,
  );

  final String label;
  final DateTime at;
  final String? note;
}

class SellerPart {
  const SellerPart({
    required this.number,
    required this.storeName,
    required this.status,
    required this.statusLabel,
    required this.step,
    this.estimatedDelivery,
    this.cancelReason,
    required this.lines,
    required this.totalMinor,
    required this.shippingMinor,
    this.history = const [],
  });

  factory SellerPart.fromJson(Map<String, dynamic> json) => SellerPart(
    number: json['number'] as String,
    storeName:
        (json['store'] as Map<String, dynamic>?)?['name'] as String? ?? '',
    status: json['status'] as String,
    statusLabel: json['status_label'] as String,
    step: json['step'] as int? ?? 0,
    estimatedDelivery: DateTime.tryParse(
      json['estimated_delivery_date'] as String? ?? '',
    ),
    cancelReason: json['cancel_reason'] as String?,
    lines: [
      for (final i in json['items'] as List)
        OrderLine.fromJson(i as Map<String, dynamic>),
    ],
    totalMinor: json['total_minor'] as int,
    shippingMinor: json['shipping_minor'] as int? ?? 0,
    history: [
      for (final h in json['history'] as List? ?? const [])
        TimelineEntry.fromJson(h as Map<String, dynamic>),
    ],
  );

  final String number;
  final String storeName;
  final String status;
  final String statusLabel;

  /// 0 placed, 1 confirmed/preparing, 2 on the way, 3 delivered; -1 cancelled.
  final int step;
  final DateTime? estimatedDelivery;
  final String? cancelReason;
  final List<OrderLine> lines;
  final int totalMinor;
  final int shippingMinor;
  final List<TimelineEntry> history;
}

class OrderDetail {
  const OrderDetail({
    required this.summary,
    required this.address,
    required this.paymentLabel,
    required this.totals,
    this.couponCode,
    required this.parts,
    this.canCancel = false,
    this.canConfirmReceipt = false,
    this.payment,
  });

  factory OrderDetail.fromJson(Map<String, dynamic> json) => OrderDetail(
    summary: OrderSummary.fromJson(json),
    address: Map<String, dynamic>.from(json['address'] as Map),
    paymentLabel: json['payment_status_label'] as String? ?? '',
    totals: Totals.fromJson(json['totals'] as Map<String, dynamic>),
    couponCode: json['coupon_code'] as String?,
    parts: [
      for (final p in json['seller_orders'] as List)
        SellerPart.fromJson(p as Map<String, dynamic>),
    ],
    canCancel: json['can_cancel'] as bool? ?? false,
    canConfirmReceipt: json['can_confirm_receipt'] as bool? ?? false,
    payment: json['payment_action'] == null
        ? null
        : PaymentAction.fromJson(
            json['payment_action'] as Map<String, dynamic>,
          ),
  );

  final OrderSummary summary;
  final Map<String, dynamic> address;
  final String paymentLabel;
  final Totals totals;
  final String? couponCode;
  final List<SellerPart> parts;
  final bool canCancel;
  final bool canConfirmReceipt;

  /// Set while a Teryaq Bank payment is waiting: how to open it.
  final PaymentAction? payment;
}

/// An unpaid Teryaq Bank payment: the link the bank app opens.
class PaymentAction {
  const PaymentAction({
    required this.link,
    required this.amountMinor,
    this.expiresAt,
  });

  factory PaymentAction.fromJson(Map<String, dynamic> json) => PaymentAction(
    link: json['qr_payload'] as String,
    amountMinor: json['amount_minor'] as int? ?? 0,
    expiresAt: DateTime.tryParse('${json['expires_at']}')?.toLocal(),
  );

  final String link;
  final int amountMinor;
  final DateTime? expiresAt;
}

String formatDate(DateTime d) => '${d.day}/${d.month}/${d.year}';
