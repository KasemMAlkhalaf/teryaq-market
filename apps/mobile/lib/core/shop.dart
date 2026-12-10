import 'package:flutter/foundation.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'api/api_client.dart';
import 'api/shop_models.dart';
import 'session.dart';

/// Where recent searches are kept on the device (never sent to the server).
abstract interface class RecentSearchStore {
  Future<List<String>> load();
  Future<void> save(List<String> searches);
}

class PrefsRecentSearchStore implements RecentSearchStore {
  static const _key = 'teryaq_market_recent_searches';

  @override
  Future<List<String>> load() async =>
      (await SharedPreferences.getInstance()).getStringList(_key) ?? const [];

  @override
  Future<void> save(List<String> searches) async =>
      (await SharedPreferences.getInstance()).setStringList(_key, searches);
}

class MemoryRecentSearchStore implements RecentSearchStore {
  List<String> _items = const [];

  @override
  Future<List<String>> load() async => _items;

  @override
  Future<void> save(List<String> searches) async => _items = searches;
}

/// A product picked for comparison.
typedef CompareItem = ({String slug, String name, String? imageUrl});

/// Shopping state shared by every screen: favorites, the comparison list,
/// the cart badge and recent searches. Favorites and the cart live on the
/// server and need sign-in; comparison and recent searches stay on the device.
class ShopController extends ChangeNotifier {
  ShopController({
    required this.api,
    required this.session,
    RecentSearchStore? recent,
  }) : _recentStore = recent ?? PrefsRecentSearchStore() {
    session.addListener(_onSession);
    _recentStore
        .load()
        .then((items) {
          _recent = items;
          notifyListeners();
        })
        .catchError((_) {});
  }

  static const maxCompare = 4;
  static const maxRecent = 10;

  final ApiClient api;
  final SessionController session;
  final RecentSearchStore _recentStore;

  bool? _wasSignedIn;
  Set<int> _favorites = {};
  final List<CompareItem> _compare = [];
  int _cartCount = 0;
  List<String> _recent = const [];

  Set<int> get favorites => _favorites;
  List<CompareItem> get compare => List.unmodifiable(_compare);
  int get cartCount => _cartCount;
  List<String> get recentSearches => _recent;

  bool isFavorite(int productId) => _favorites.contains(productId);
  bool inCompare(String slug) => _compare.any((c) => c.slug == slug);

  Future<void> _onSession() async {
    final signedIn = session.signedIn;
    if (signedIn == _wasSignedIn) return;
    _wasSignedIn = signedIn;
    if (!signedIn) {
      _favorites = {};
      _cartCount = 0;
      notifyListeners();
      return;
    }
    try {
      _favorites = await api.favoriteIds();
      _cartCount = (await api.cart()).itemsCount;
    } on ApiException {
      // Badges stay empty; screens load their own data anyway.
    }
    notifyListeners();
  }

  /// The server said this product is a favorite (e.g. on its page).
  void markFavorite(int productId) {
    if (_favorites.contains(productId)) return;
    _favorites = {..._favorites, productId};
    // Called while a page builds: tell listeners after this frame.
    Future.microtask(notifyListeners);
  }

  /// Saves or unsaves. Callers make sure the customer is signed in.
  Future<void> toggleFavorite(int productId) async {
    final add = !_favorites.contains(productId);
    Set<int> withChange(bool adding) {
      final next = {..._favorites};
      adding ? next.add(productId) : next.remove(productId);
      return next;
    }

    // Optimistic: the heart changes at once, and goes back if the call fails.
    _favorites = withChange(add);
    notifyListeners();
    try {
      await api.setFavorite(productId, add);
    } on ApiException {
      _favorites = withChange(!add);
      notifyListeners();
      rethrow;
    }
  }

  /// Adds or removes; false when the list is already full.
  bool toggleCompare(CompareItem item) {
    final index = _compare.indexWhere((c) => c.slug == item.slug);
    if (index >= 0) {
      _compare.removeAt(index);
    } else {
      if (_compare.length >= maxCompare) return false;
      _compare.add(item);
    }
    notifyListeners();
    return true;
  }

  void clearCompare() {
    _compare.clear();
    notifyListeners();
  }

  Future<CartView> addToCart(int offerId, {int quantity = 1}) async =>
      updateCart(await api.addToCart(offerId, quantity: quantity));

  /// Keeps the badge in step with the last cart the server returned.
  CartView updateCart(CartView cart) {
    _cartCount = cart.itemsCount;
    notifyListeners();
    return cart;
  }

  Future<void> rememberSearch(String query) async {
    final q = query.trim();
    if (q.isEmpty) return;
    _recent = [q, ..._recent.where((r) => r != q)].take(maxRecent).toList();
    notifyListeners();
    await _recentStore.save(_recent);
  }

  Future<void> clearRecent() async {
    _recent = const [];
    notifyListeners();
    await _recentStore.save(_recent);
  }

  @override
  void dispose() {
    session.removeListener(_onSession);
    super.dispose();
  }
}
