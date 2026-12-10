import 'package:flutter_secure_storage/flutter_secure_storage.dart';

/// Where the API token lives between app launches.
abstract interface class TokenStore {
  Future<String?> read();
  Future<void> write(String? token);
}

/// Android Keystore / iOS Keychain via flutter_secure_storage.
class SecureTokenStore implements TokenStore {
  SecureTokenStore([FlutterSecureStorage? storage])
    : _storage = storage ?? const FlutterSecureStorage();

  static const _key = 'teryaq_market_token';
  final FlutterSecureStorage _storage;

  @override
  Future<String?> read() => _storage.read(key: _key);

  @override
  Future<void> write(String? token) => token == null
      ? _storage.delete(key: _key)
      : _storage.write(key: _key, value: token);
}

/// For tests, and anywhere a token should not outlive the session.
class MemoryTokenStore implements TokenStore {
  String? _token;

  @override
  Future<String?> read() async => _token;

  @override
  Future<void> write(String? token) async => _token = token;
}
