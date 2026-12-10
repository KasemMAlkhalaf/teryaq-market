import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/session.dart';
import 'auth_widgets.dart';
import 'forgot_password_screen.dart';
import 'register_screen.dart';

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key, required this.session});

  final SessionController session;

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _phone = TextEditingController();
  final _password = TextEditingController();
  FormErrors _errors = FormErrors();
  bool _busy = false;

  @override
  void dispose() {
    _phone.dispose();
    _password.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    setState(() {
      _busy = true;
      _errors = FormErrors();
    });
    try {
      await widget.session.login(_phone.text.trim(), _password.text);
      if (mounted) Navigator.of(context).popUntil((r) => r.isFirst);
    } on ApiException catch (e) {
      if (mounted) setState(() => _errors = FormErrors(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AuthScaffold(
      title: 'تسجيل الدخول',
      subtitle: 'أهلاً بعودتك إلى ترياق ماركت',
      children: [
        if (_errors.general case final message?) MessageBox(message),
        AutofillGroup(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              PhoneField(controller: _phone, error: _errors.field('phone')),
              const SizedBox(height: 12),
              PasswordField(
                controller: _password,
                error: _errors.field('password'),
                onSubmitted: _submit,
              ),
            ],
          ),
        ),
        Align(
          alignment: AlignmentDirectional.centerEnd,
          child: TextButton(
            onPressed: () => Navigator.of(context).push(
              MaterialPageRoute<void>(
                builder: (_) => ForgotPasswordScreen(
                  session: widget.session,
                  initialPhone: _phone.text.trim(),
                ),
              ),
            ),
            child: const Text('نسيت كلمة المرور؟'),
          ),
        ),
        const SizedBox(height: 8),
        PrimaryButton(label: 'دخول', loading: _busy, onPressed: _submit),
        const SizedBox(height: 16),
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Text('ما عندك حساب؟'),
            TextButton(
              onPressed: () => Navigator.of(context).pushReplacement(
                MaterialPageRoute<void>(
                  builder: (_) => RegisterScreen(session: widget.session),
                ),
              ),
              child: const Text('أنشئ حساباً'),
            ),
          ],
        ),
      ],
    );
  }
}
