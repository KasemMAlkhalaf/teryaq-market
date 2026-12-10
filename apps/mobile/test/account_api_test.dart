import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:teryaq_market/core/api/api_client.dart';
import 'package:teryaq_market/core/api/models.dart';
import 'package:teryaq_market/core/token_store.dart';

http.Response _json(Object body, [int status = 200]) =>
    http.Response.bytes(utf8.encode(jsonEncode(body)), status);

void main() {
  test('non-list error details (retry_after) are read, not a crash', () async {
    final api = ApiClient(
      baseUrl: 'http://api.test/api/v1',
      client: MockClient(
        (_) async => _json({
          'error': {
            'code': 'code_cooldown',
            'message': 'انتظر 42 ثانية قبل طلب رمز جديد.',
            'details': {'retry_after': 42},
          },
        }, 429),
      ),
    );

    await expectLater(
      api.sendPhoneCode(),
      throwsA(
        isA<ApiException>()
            .having((e) => e.code, 'code', 'code_cooldown')
            .having((e) => e.field('retry_after'), 'retry_after', '42'),
      ),
    );
  });

  test(
    'a sent code carries the dev code only when the server gives one',
    () async {
      var withMeta = true;
      final api = ApiClient(
        baseUrl: 'http://api.test/api/v1',
        client: MockClient(
          (_) async => _json({
            'data': {'message': 'أرسلنا رمز التأكيد إلى رقمك.'},
            if (withMeta) 'meta': {'dev_code': '123456'},
          }),
        ),
      );

      expect((await api.forgotPassword('0933123456')).devCode, '123456');
      withMeta = false;
      final sent = await api.forgotPassword('0933123456');
      expect(sent.devCode, isNull);
      expect(sent.message, 'أرسلنا رمز التأكيد إلى رقمك.');
    },
  );

  test('password reset stores the new token; profile update sends only what changed', () async {
    late Map<String, dynamic> patched;
    final store = MemoryTokenStore();
    final user = {
      'id': 1,
      'name': 'سارة',
      'phone': '+963933123456',
      'phone_verified': true,
      'roles': ['customer'],
    };
    final api = ApiClient(
      baseUrl: 'http://api.test/api/v1',
      tokens: store,
      client: MockClient((request) async {
        if (request.url.path.endsWith('password/reset')) {
          return _json({
            'data': {'user': user, 'token': 'fresh-token'},
          });
        }
        patched = jsonDecode(request.body) as Map<String, dynamic>;
        expect(request.headers['Authorization'], 'Bearer fresh-token');
        return _json({
          'data': {...user, 'name': patched['name']},
        });
      }),
    );

    await api.resetPassword(
      phone: '0933123456',
      code: '123456',
      password: 'newpass123',
    );
    expect(await store.read(), 'fresh-token');

    final updated = await api.updateProfile(name: 'سارة أحمد');
    expect(patched, {'name': 'سارة أحمد'});
    expect(updated.name, 'سارة أحمد');
    expect(updated.localPhone, '0933 123 456');
  });

  test('Syrian numbers are shown the local way', () {
    expect(formatSyrianPhone('+963944555666'), '0944 555 666');
    expect(formatSyrianPhone('unknown'), 'unknown');
  });
}
