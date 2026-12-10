/// Dart mirror of the /api/v1 contract (docs/api/openapi.yaml). The web apps
/// use packages/shared-types for the same shapes.
library;

class ServiceCheck {
  const ServiceCheck({required this.up, required this.ms});

  factory ServiceCheck.fromJson(Map<String, dynamic> json) => ServiceCheck(
    up: json['status'] == 'up',
    ms: (json['ms'] as num).toDouble(),
  );

  final bool up;
  final double ms;
}

class Health {
  const Health({required this.ok, required this.checks});

  factory Health.fromJson(Map<String, dynamic> json) => Health(
    ok: json['status'] == 'ok',
    checks: {
      for (final e in (json['checks'] as Map<String, dynamic>).entries)
        e.key: ServiceCheck.fromJson(e.value as Map<String, dynamic>),
    },
  );

  final bool ok;

  /// database, redis, search, storage.
  final Map<String, ServiceCheck> checks;
}

class User {
  const User({
    required this.id,
    required this.name,
    required this.phone,
    required this.phoneVerified,
    this.email,
    this.roles = const [],
  });

  factory User.fromJson(Map<String, dynamic> json) => User(
    id: json['id'] as int,
    name: json['name'] as String,
    phone: json['phone'] as String,
    phoneVerified: json['phone_verified'] as bool? ?? false,
    email: json['email'] as String?,
    roles: [for (final r in json['roles'] as List? ?? const []) r as String],
  );

  final int id;
  final String name;

  /// E.164, e.g. +963933123456.
  final String phone;
  final bool phoneVerified;
  final String? email;
  final List<String> roles;

  /// +963933123456 -> 0933 123 456, the way Syrians read numbers.
  String get localPhone => formatSyrianPhone(phone);
}

String formatSyrianPhone(String e164) {
  final m = RegExp(r'^\+963(9\d{2})(\d{3})(\d{3})$').firstMatch(e164);
  return m == null ? e164 : '0${m[1]} ${m[2]} ${m[3]}';
}

/// A code was (or, for password recovery, may have been) sent by SMS.
class CodeSent {
  const CodeSent({required this.message, this.devCode});

  factory CodeSent.fromJson(Map<String, dynamic>? json) => CodeSent(
    message:
        (json?['data'] as Map<String, dynamic>?)?['message'] as String? ??
        'تم إرسال الرمز.',
    devCode: (json?['meta'] as Map<String, dynamic>?)?['dev_code'] as String?,
  );

  final String message;

  /// Local development only (no SMS provider): the server hands the code
  /// back so the flow can be tried. Always null against a real deployment.
  final String? devCode;
}

class Session {
  const Session({required this.user, required this.token});

  factory Session.fromJson(Map<String, dynamic> json) => Session(
    user: User.fromJson(json['user'] as Map<String, dynamic>),
    token: json['token'] as String,
  );

  final User user;
  final String token;
}
