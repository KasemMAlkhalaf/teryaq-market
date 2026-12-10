import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/session.dart';
import 'auth_widgets.dart';

/// Password recovery in two steps: the number, then the SMS code and a new
/// password. Ends signed in.
class ForgotPasswordScreen extends StatefulWidget {
  const ForgotPasswordScreen({
    super.key,
    required this.session,
    this.initialPhone = '',
  });

  final SessionController session;
  final String initialPhone;

  @override
  State<ForgotPasswordScreen> createState() => _ForgotPasswordScreenState();
}

class _ForgotPasswordScreenState extends State<ForgotPasswordScreen> {
  late final _phone = TextEditingController(text: widget.initialPhone);
  final _code = TextEditingController();
  final _password = TextEditingController();
  FormErrors _errors = FormErrors();
  String? _info;
  String? _devCode;
  bool _codeSent = false;
  bool _busy = false;

  @override
  void dispose() {
    _phone.dispose();
    _code.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _run(Future<void> Function() action) async {
    setState(() {
      _busy = true;
      _errors = FormErrors();
    });
    try {
      await action();
    } on ApiException catch (e) {
      if (mounted) setState(() => _errors = FormErrors(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _sendCode() => _run(() async {
    final sent = await widget.session.api.forgotPassword(_phone.text.trim());
    if (!mounted) return;
    setState(() {
      _codeSent = true;
      _info = sent.message;
      _devCode = sent.devCode;
    });
  });

  Future<void> _reset() => _run(() async {
    await widget.session.resetPassword(
      _phone.text.trim(),
      _code.text,
      _password.text,
    );
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('تم تغيير كلمة المرور وتسجيل دخولك')),
    );
    Navigator.of(context).popUntil((r) => r.isFirst);
  });

  @override
  Widget build(BuildContext context) {
    return AuthScaffold(
      title: 'استعادة كلمة المرور',
      subtitle: _codeSent
          ? 'أدخل الرمز وكلمة المرور الجديدة'
          : 'نرسل لك رمزاً برسالة نصية',
      children: [
        if (_errors.general case final message?)
          MessageBox(message)
        else if (_info case final info?)
          MessageBox(info, error: false),
        if (_devCode case final code?) DevCodeHint(code),
        PhoneField(controller: _phone, error: _errors.field('phone')),
        if (_codeSent) ...[
          const SizedBox(height: 12),
          CodeField(controller: _code, error: _errors.field('code')),
          const SizedBox(height: 12),
          PasswordField(
            controller: _password,
            label: 'كلمة المرور الجديدة',
            error: _errors.field('password'),
            newPassword: true,
            onSubmitted: _reset,
          ),
        ],
        const SizedBox(height: 20),
        PrimaryButton(
          label: _codeSent ? 'تغيير كلمة المرور' : 'إرسال الرمز',
          loading: _busy,
          onPressed: _codeSent ? _reset : _sendCode,
        ),
        if (_codeSent)
          TextButton(
            onPressed: _busy ? null : _sendCode,
            child: const Text('إعادة إرسال الرمز'),
          ),
      ],
    );
  }
}
