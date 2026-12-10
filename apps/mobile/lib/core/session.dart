import 'package:flutter/foundation.dart';

import 'api/api_client.dart';
import 'api/models.dart';

/// Who is signed in. Screens listen to it; it owns no UI.
class SessionController extends ChangeNotifier {
  SessionController(this.api);

  final ApiClient api;

  User? _user;
  User? get user => _user;
  bool get signedIn => _user != null;

  /// On launch: a stored token is checked against the server. An expired or
  /// revoked token is dropped; a network failure keeps it for next time.
  Future<void> restore() async {
    if (!await api.hasToken()) return;
    try {
      _set(await api.me());
    } on ApiException catch (e) {
      if (e.status == 401 || e.status == 403) await api.forgetToken();
    }
  }

  Future<User> login(String phone, String password) async =>
      _set((await api.login(phone: phone, password: password)).user);

  Future<User> register(String name, String phone, String password) async =>
      _set(
        (await api.register(name: name, phone: phone, password: password)).user,
      );

  Future<User> resetPassword(
    String phone,
    String code,
    String password,
  ) async => _set(
    (await api.resetPassword(
      phone: phone,
      code: code,
      password: password,
    )).user,
  );

  Future<User> verifyPhone(String code) async =>
      _set(await api.verifyPhone(code));

  Future<User> updateName(String name) async =>
      _set(await api.updateProfile(name: name));

  Future<void> logout() async {
    try {
      await api.logout();
    } on ApiException {
      // Signed out locally either way; the token is already forgotten.
    }
    _user = null;
    notifyListeners();
  }

  User _set(User user) {
    _user = user;
    notifyListeners();
    return user;
  }
}
