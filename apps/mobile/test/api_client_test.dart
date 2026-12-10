import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_market/core/api/api_client.dart';
import 'package:teryaq_market/core/token_store.dart';

http.Response _json(int status, Object? body) => http.Response.bytes(
  body == null ? const [] : utf8.encode(jsonEncode(body)),
  status,
);

const _health = {
  'status': 'degraded',
  'checks': {
    'database': {'status': 'up', 'ms': 3.1},
    'search': {'status': 'down', 'ms': 2000},
  },
};

void main() {
  test('login stores the token and later calls send it', () async {
    final tokens = MemoryTokenStore();
    final seen = <http.Request>[];
    final api = ApiClient(
      baseUrl: 'http://api.test/api/v1/',
      tokens: tokens,
      client: MockClient((request) async {
        seen.add(request);
        if (request.url.path.endsWith('login')) {
          return _json(200, {
            'data': {
              'token': '1|abc',
              'user': {
                'id': 1,
                'name': 'سارة',
                'phone': '+963933123456',
                'phone_verified': true,
                'roles': ['customer'],
              },
            },
          });
        }
        return _json(200, {
          'data': {
            'id': 1,
            'name': 'سارة',
            'phone': '+963933123456',
            'phone_verified': true,
          },
        });
      }),
    );

    final session = await api.login(phone: '0933123456', password: 'secret123');
    final me = await api.me();

    expect(session.user.roles, ['customer']);
    expect(await tokens.read(), '1|abc');
    expect(me.name, 'سارة');
    expect(seen.first.url.toString(), 'http://api.test/api/v1/auth/login');
    expect(seen.last.headers['Authorization'], 'Bearer 1|abc');
    expect(jsonDecode(seen.first.body), {
      'phone': '0933123456',
      'password': 'secret123',
    });
  });

  test(
    'errors carry the backend code, Arabic message and field messages',
    () async {
      final api = ApiClient(
        baseUrl: 'http://api.test/api/v1',
        client: MockClient(
          (_) async => _json(422, {
            'error': {
              'code': 'validation_failed',
              'message': 'البيانات المدخلة غير صحيحة.',
              'details': {
                'phone': ['هذا الرقم مسجّل مسبقاً.'],
              },
            },
          }),
        ),
      );

      await expectLater(
        api.register(name: 'x', phone: '0933', password: 'p'),
        throwsA(
          isA<ApiException>()
              .having((e) => e.status, 'status', 422)
              .having((e) => e.code, 'code', 'validation_failed')
              .having(
                (e) => e.field('phone'),
                'phone',
                'هذا الرقم مسجّل مسبقاً.',
              ),
        ),
      );
    },
  );

  test('health reads the body of a 503 instead of failing', () async {
    final api = ApiClient(
      baseUrl: 'http://api.test/api/v1',
      client: MockClient((_) async => _json(503, {'data': _health})),
    );

    final health = await api.health();

    expect(health.ok, isFalse);
    expect(health.checks['database']!.up, isTrue);
    expect(health.checks['search']!.up, isFalse);
  });

  test('no network becomes a friendly error', () async {
    final api = ApiClient(
      baseUrl: 'http://api.test/api/v1',
      client: MockClient((_) async => throw http.ClientException('offline')),
    );

    await expectLater(
      api.health(),
      throwsA(
        isA<ApiException>().having((e) => e.code, 'code', 'network_error'),
      ),
    );
  });

  test('logout forgets the token even if the server call fails', () async {
    final tokens = MemoryTokenStore();
    await tokens.write('1|abc');
    final api = ApiClient(
      baseUrl: 'http://api.test/api/v1',
      tokens: tokens,
      client: MockClient(
        (_) async => _json(401, {
          'error': {'code': 'unauthenticated', 'message': 'x'},
        }),
      ),
    );

    await expectLater(api.logout(), throwsA(isA<ApiException>()));
    expect(await tokens.read(), isNull);
  });
}
