import 'dart:convert';

import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_market/core/api/api_client.dart';
import 'package:teryaq_market/core/token_store.dart';

/// A tiny in-memory stand-in for the /api/v1 auth endpoints, close enough to
/// the real contract (shapes, codes, Arabic messages) to drive the screens.
class FakeBackend {
  final users = <String, Map<String, dynamic>>{};
  final tokens = <String, String>{}; // token -> phone
  final requests = <String>[];
  String code = '482913';
  bool exposeDevCode = true;
  int _ids = 0;

  final store = MemoryTokenStore();

  ApiClient client() => ApiClient(
    baseUrl: 'http://api.test/api/v1',
    tokens: store,
    client: MockClient(_handle),
  );

  void addUser(
    String phone,
    String name,
    String password, {
    bool verified = true,
  }) {
    users[phone] = {
      'id': ++_ids,
      'name': name,
      'phone': phone,
      'password': password,
      'phone_verified': verified,
    };
  }

  static String? normalize(String input) {
    final digits = input.replaceAll(RegExp(r'[\s-]'), '');
    final m = RegExp(r'^(?:\+963|00963|0)?(9\d{8})$').firstMatch(digits);
    return m == null ? null : '+963${m[1]}';
  }

  Map<String, dynamic> _public(Map<String, dynamic> u) => {
    'id': u['id'],
    'name': u['name'],
    'phone': u['phone'],
    'phone_verified': u['phone_verified'],
    'email': null,
    'roles': ['customer'],
  };

  Map<String, dynamic> _session(Map<String, dynamic> u) {
    final token = 'tok-${u['id']}-${tokens.length}';
    tokens[token] = u['phone'] as String;
    return {'user': _public(u), 'token': token, 'token_type': 'Bearer'};
  }

  http.Response _json(Object body, [int status = 200]) =>
      http.Response.bytes(utf8.encode(jsonEncode(body)), status);

  http.Response _error(
    int status,
    String code,
    String message, [
    Map<String, dynamic>? details,
  ]) => _json({
    'error': {'code': code, 'message': message, 'details': ?details},
  }, status);

  http.Response _codeSent(String message, [int status = 200]) => _json({
    'data': {'message': message},
    if (exposeDevCode) 'meta': {'dev_code': code},
  }, status);

  Future<http.Response> _handle(http.Request request) async {
    final path = request.url.path.replaceFirst('/api/v1/', '');
    requests.add('${request.method} $path');
    final body = request.body.isEmpty
        ? <String, dynamic>{}
        : jsonDecode(request.body) as Map<String, dynamic>;
    final token = request.headers['Authorization']?.replaceFirst('Bearer ', '');
    final me = token == null ? null : users[tokens[token]];

    switch ('${request.method} $path') {
      case 'POST auth/login':
        final user = users[normalize(body['phone'] as String) ?? ''];
        if (user == null || user['password'] != body['password']) {
          return _error(
            401,
            'invalid_credentials',
            'رقم الهاتف أو كلمة المرور غير صحيحة.',
          );
        }
        return _json({'data': _session(user)});

      case 'POST auth/register':
        final phone = normalize(body['phone'] as String);
        if (phone == null || users.containsKey(phone)) {
          return _error(
            422,
            'validation_failed',
            'البيانات المدخلة غير صحيحة.',
            {
              'phone': [
                phone == null
                    ? 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).'
                    : 'هذا الرقم مسجّل مسبقاً.',
              ],
            },
          );
        }
        addUser(
          phone,
          body['name'] as String,
          body['password'] as String,
          verified: false,
        );
        return _json({'data': _session(users[phone]!)}, 201);

      case 'GET auth/me':
        if (me == null) {
          return _error(401, 'unauthenticated', 'يجب تسجيل الدخول.');
        }
        return _json({'data': _public(me)});

      case 'POST auth/logout':
        tokens.remove(token);
        return http.Response('', 204);

      case 'POST auth/phone/send-code':
        if (me == null) {
          return _error(401, 'unauthenticated', 'يجب تسجيل الدخول.');
        }
        return _codeSent('أرسلنا رمز التأكيد إلى رقمك.');

      case 'POST auth/phone/verify':
        if (me == null) {
          return _error(401, 'unauthenticated', 'يجب تسجيل الدخول.');
        }
        if (body['code'] != code) {
          return _error(
            422,
            'code_invalid',
            'الرمز غير صحيح أو انتهت صلاحيته.',
          );
        }
        me['phone_verified'] = true;
        return _json({'data': _public(me)});

      case 'POST auth/password/forgot':
        return _codeSent(
          'إذا كان الرقم مسجّلاً فسيصله رمز لاستعادة كلمة المرور.',
          202,
        );

      case 'POST auth/password/reset':
        final user = users[normalize(body['phone'] as String) ?? ''];
        if (user == null || body['code'] != code) {
          return _error(
            422,
            'code_invalid',
            'الرمز غير صحيح أو انتهت صلاحيته.',
          );
        }
        user['password'] = body['password'];
        tokens.removeWhere((_, phone) => phone == user['phone']);
        return _json({'data': _session(user)});

      case 'PATCH auth/me':
        if (me == null) {
          return _error(401, 'unauthenticated', 'يجب تسجيل الدخول.');
        }
        if (body['name'] case final String name) me['name'] = name;
        return _json({'data': _public(me)});

      case 'GET health':
        return _json({
          'data': {
            'status': 'ok',
            'checks': {
              'database': {'status': 'up', 'ms': 1},
            },
          },
        });
    }
    return _error(404, 'not_found', 'العنصر المطلوب غير موجود.');
  }
}
