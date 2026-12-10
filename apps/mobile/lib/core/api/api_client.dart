import 'dart:convert';

import 'package:http/http.dart' as http;

import '../token_store.dart';
import 'catalog_models.dart';
import 'models.dart';
import 'order_models.dart';
import 'shop_models.dart';

/// A failed API call: the backend's stable [code], its Arabic [message], and
/// per-field messages for validation errors.
class ApiException implements Exception {
  const ApiException(this.status, this.code, this.message, [this.details]);

  final int status;
  final String code;
  final String message;
  final Map<String, List<String>>? details;

  /// First message the server gave for a form field.
  String? field(String name) => details?[name]?.first;

  @override
  String toString() => message;
}

/// Client for the Teryaq Market /api/v1 (responses: {"data"} or {"error"}).
class ApiClient {
  ApiClient({required String baseUrl, TokenStore? tokens, http.Client? client})
    : _base = baseUrl.replaceAll(RegExp(r'/+$'), ''),
      _tokens = tokens ?? MemoryTokenStore(),
      _client = client ?? http.Client();

  final String _base;
  final TokenStore _tokens;
  final http.Client _client;

  String get baseUrl => _base;

  Future<Map<String, dynamic>?> _send(
    String method,
    String path, {
    Object? body,
    Set<int> acceptAlso = const {},
    Map<String, String> extraHeaders = const {},
  }) async {
    final headers = {
      'Accept': 'application/json',
      'Accept-Language': 'ar',
      ...extraHeaders,
    };
    if (body != null) headers['Content-Type'] = 'application/json';
    final token = await _tokens.read();
    if (token != null) headers['Authorization'] = 'Bearer $token';

    final request = http.Request(method, Uri.parse('$_base/$path'))
      ..headers.addAll(headers);
    if (body != null) request.body = jsonEncode(body);

    final http.Response response;
    try {
      response = await http.Response.fromStream(
        await _client.send(request).timeout(const Duration(seconds: 15)),
      );
    } catch (_) {
      throw const ApiException(
        0,
        'network_error',
        'تعذّر الاتصال بالخادم. تحقق من الإنترنت.',
      );
    }

    if (response.statusCode == 204) return null;
    // JSON is UTF-8; don't trust a missing charset header.
    final json = _decode(response.bodyBytes);
    if (response.statusCode >= 400 &&
        !acceptAlso.contains(response.statusCode)) {
      final error = json?['error'] as Map<String, dynamic>?;
      throw ApiException(
        response.statusCode,
        error?['code'] as String? ?? 'http_error',
        error?['message'] as String? ?? 'تعذّر تنفيذ الطلب.',
        // Validation errors: field -> [messages]. Other details (e.g.
        // retry_after: 42) become a one-item list of their text.
        (error?['details'] as Map<String, dynamic>?)?.map(
          (k, v) =>
              MapEntry(k, [if (v is List) ...v.map((m) => '$m') else '$v']),
        ),
      );
    }
    return json;
  }

  static Map<String, dynamic>? _decode(List<int> bytes) {
    try {
      return jsonDecode(utf8.decode(bytes)) as Map<String, dynamic>;
    } catch (_) {
      return null;
    }
  }

  Map<String, dynamic> _data(Map<String, dynamic>? json) =>
      json!['data'] as Map<String, dynamic>;

  /// Health comes back as 503 with the same body when something is down.
  Future<Health> health() async =>
      Health.fromJson(_data(await _send('GET', 'health', acceptAlso: {503})));

  Future<Session> register({
    required String name,
    required String phone,
    required String password,
  }) => _startSession(
    _send(
      'POST',
      'auth/register',
      body: {'name': name, 'phone': phone, 'password': password},
    ),
  );

  Future<Session> login({required String phone, required String password}) =>
      _startSession(
        _send(
          'POST',
          'auth/login',
          body: {'phone': phone, 'password': password},
        ),
      );

  Future<User> me() async =>
      User.fromJson(_data(await _send('GET', 'auth/me')));

  Future<void> logout() async {
    try {
      await _send('POST', 'auth/logout');
    } finally {
      await _tokens.write(null);
    }
  }

  // ------------------------------------------------------------- catalog

  Future<List<CategoryNode>> categories() async {
    final json = await _send('GET', 'catalog/categories');
    return [
      for (final c in json!['data'] as List)
        CategoryNode.fromJson(c as Map<String, dynamic>),
    ];
  }

  Future<Page<ProductSummary>> products({
    String? category,
    int page = 1,
  }) async {
    final query = Uri(queryParameters: {'category': ?category, 'page': '$page'})
        .query;
    final json = await _send('GET', 'catalog/products?$query');
    final meta = json!['meta'] as Map<String, dynamic>;
    return Page(
      [
        for (final p in json['data'] as List)
          ProductSummary.fromJson(p as Map<String, dynamic>),
      ],
      page: meta['page'] as int,
      lastPage: meta['last_page'] as int,
    );
  }

  Future<ProductDetail> product(String slug) async => ProductDetail.fromJson(
    _data(await _send('GET', 'catalog/products/${Uri.encodeComponent(slug)}')),
  );

  // ------------------------------------------------------- storefront

  Future<HomeData> home() async =>
      HomeData.fromJson(_data(await _send('GET', 'catalog/home')));

  Future<SearchResult> search(SearchQuery query, {int page = 1}) async =>
      SearchResult.fromJson(
        (await _send('GET', 'catalog/search?${query.toQueryString(page)}'))!,
      );

  Future<Suggestions> autocomplete(String q) async => Suggestions.fromJson(
    _data(
      await _send(
        'GET',
        'catalog/autocomplete?q=${Uri.encodeQueryComponent(q)}',
      ),
    ),
  );

  Future<List<String>> popularSearches() async {
    final json = await _send('GET', 'catalog/popular-searches');
    return [for (final q in json!['data'] as List) '$q'];
  }

  Future<List<ProductSummary>> similar(String slug) async {
    final json = await _send(
      'GET',
      'catalog/products/${Uri.encodeComponent(slug)}/similar',
    );
    return [
      for (final p in json!['data'] as List)
        ProductSummary.fromJson(p as Map<String, dynamic>),
    ];
  }

  Future<CompareResult> compare(
    List<String> slugs,
  ) async => CompareResult.fromJson(
    _data(
      await _send(
        'GET',
        'catalog/compare?products=${slugs.map(Uri.encodeQueryComponent).join(',')}',
      ),
    ),
  );

  // -------------------------------------------- favorites (signed in)

  Future<Set<int>> favoriteIds() async {
    final json = await _send('GET', 'me/favorites/ids');
    return {for (final id in json!['data'] as List) id as int};
  }

  Future<List<ProductSummary>> favorites() async {
    final json = await _send('GET', 'me/favorites?per_page=60');
    return [
      for (final p in json!['data'] as List)
        ProductSummary.fromJson(p as Map<String, dynamic>),
    ];
  }

  Future<void> setFavorite(int productId, bool favorite) async {
    await _send(favorite ? 'PUT' : 'DELETE', 'me/favorites/$productId');
  }

  // ------------------------------------------------- cart (signed in)

  Future<CartView> cart() async =>
      CartView.fromJson(_data(await _send('GET', 'cart')));

  Future<CartView> addToCart(int offerId, {int quantity = 1}) async =>
      CartView.fromJson(
        _data(
          await _send(
            'POST',
            'cart/items',
            body: {'offer_id': offerId, 'quantity': quantity},
          ),
        ),
      );

  Future<CartView> setCartQuantity(int itemId, int quantity) async =>
      CartView.fromJson(
        _data(
          await _send(
            'PATCH',
            'cart/items/$itemId',
            body: {'quantity': quantity},
          ),
        ),
      );

  Future<CartView> removeCartItem(int itemId) async =>
      CartView.fromJson(_data(await _send('DELETE', 'cart/items/$itemId')));

  // ---------------------------------------- addresses, checkout, orders

  Future<List<Address>> addresses() async {
    final json = await _send('GET', 'me/addresses');
    return [
      for (final a in json!['data'] as List)
        Address.fromJson(a as Map<String, dynamic>),
    ];
  }

  Future<Address> saveAddress(Map<String, Object?> fields, {int? id}) async =>
      Address.fromJson(
        _data(
          await _send(
            id == null ? 'POST' : 'PATCH',
            id == null ? 'me/addresses' : 'me/addresses/$id',
            body: fields,
          ),
        ),
      );

  Future<void> deleteAddress(int id) async {
    await _send('DELETE', 'me/addresses/$id');
  }

  Future<CheckoutPreview> checkoutPreview({
    int? addressId,
    String? coupon,
  }) async {
    final query = Uri(
      queryParameters: {
        'address_id': ?addressId?.toString(),
        'coupon_code': ?coupon,
      },
    ).query;
    return CheckoutPreview.fromJson(
      _data(await _send('GET', 'checkout${query.isEmpty ? '' : '?$query'}')),
    );
  }

  /// Places the order. Re-sending with the same [idempotencyKey] (after a
  /// timeout, a double tap) returns the same order instead of a second one.
  Future<OrderDetail> placeOrder({
    required String idempotencyKey,
    required int addressId,
    required String paymentMethod,
    String? coupon,
    String? notes,
    int? expectedTotalMinor,
  }) async => OrderDetail.fromJson(
    _data(
      await _send(
        'POST',
        'checkout',
        extraHeaders: {'Idempotency-Key': idempotencyKey},
        body: {
          'address_id': addressId,
          'payment_method': paymentMethod,
          'coupon_code': ?coupon,
          'notes': ?notes,
          'expected_total_minor': ?expectedTotalMinor,
        },
      ),
    ),
  );

  Future<List<OrderSummary>> orders() async {
    final json = await _send('GET', 'orders?per_page=50');
    return [
      for (final o in json!['data'] as List)
        OrderSummary.fromJson(o as Map<String, dynamic>),
    ];
  }

  Future<OrderDetail> order(String number) async => OrderDetail.fromJson(
    _data(await _send('GET', 'orders/${Uri.encodeComponent(number)}')),
  );

  Future<OrderDetail> cancelOrder(String number, {String? reason}) async =>
      OrderDetail.fromJson(
        _data(
          await _send(
            'POST',
            'orders/${Uri.encodeComponent(number)}/cancel',
            body: {'reason': ?reason},
          ),
        ),
      );

  Future<OrderDetail> confirmReceipt(String number) async =>
      OrderDetail.fromJson(
        _data(
          await _send(
            'POST',
            'orders/${Uri.encodeComponent(number)}/confirm-receipt',
          ),
        ),
      );

  /// Whether a token is stored (the user may still need [me] to confirm it).
  Future<bool> hasToken() async => await _tokens.read() != null;

  /// Forgets the stored token without calling the server (e.g. it expired).
  Future<void> forgetToken() => _tokens.write(null);

  Future<User> updateProfile({String? name, String? email}) async =>
      User.fromJson(
        _data(
          await _send(
            'PATCH',
            'auth/me',
            body: {'name': ?name, 'email': ?email},
          ),
        ),
      );

  /// Sends a confirmation code by SMS to the signed-in user's number.
  Future<CodeSent> sendPhoneCode() async =>
      CodeSent.fromJson(await _send('POST', 'auth/phone/send-code'));

  Future<User> verifyPhone(String code) async => User.fromJson(
    _data(await _send('POST', 'auth/phone/verify', body: {'code': code})),
  );

  /// Always "sent" from the caller's point of view: the server doesn't say
  /// whether the number has an account.
  Future<CodeSent> forgotPassword(String phone) async => CodeSent.fromJson(
    await _send('POST', 'auth/password/forgot', body: {'phone': phone}),
  );

  /// Sets a new password with the SMS code, and signs in.
  Future<Session> resetPassword({
    required String phone,
    required String code,
    required String password,
  }) => _startSession(
    _send(
      'POST',
      'auth/password/reset',
      body: {'phone': phone, 'code': code, 'password': password},
    ),
  );

  Future<void> changePassword({
    required String current,
    required String password,
  }) async {
    await _send(
      'POST',
      'auth/password/change',
      body: {'current_password': current, 'password': password},
    );
  }

  Future<Session> _startSession(Future<Map<String, dynamic>?> call) async {
    final session = Session.fromJson(_data(await call));
    await _tokens.write(session.token);
    return session;
  }
}
