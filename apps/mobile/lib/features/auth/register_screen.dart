import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/session.dart';
import 'auth_widgets.dart';
import 'login_screen.dart';
import 'verify_phone_screen.dart';

/// Registration (profile creation: name, number, password), then the number
/// is confirmed by SMS on the next screen.
class RegisterScreen extends StatefulWidget {
  const RegisterScreen({super.key, required this.session});

  final SessionController session;

  @override
  State<RegisterScreen> createState() => _RegisterScreenState();
}

class _RegisterScreenState extends State<RegisterScreen> {
  final _name = TextEditingController();
  final _phone = TextEditingController();
  final _password = TextEditingController();
  FormErrors _errors = FormErrors();
  bool _busy = false;

  @override
  void dispose() {
    _name.dispose();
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
      await widget.session.register(
        _name.text.trim(),
        _phone.text.trim(),
        _password.text,
      );
      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute<void>(
          builder: (_) => VerifyPhoneScreen(session: widget.session),
        ),
      );
    } on ApiException catch (e) {
      if (mounted) setState(() => _errors = FormErrors(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AuthScaffold(
      title: 'حساب جديد',
      subtitle: 'تسوّق من متاجر متعددة بحساب واحد',
      children: [
        if (_errors.general case final message?) MessageBox(message),
        AutofillGroup(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              TextField(
                controller: _name,
                textInputAction: TextInputAction.next,
                autofillHints: const [AutofillHints.name],
                decoration: fieldDecoration(
                  'الاسم',
                  error: _errors.field('name'),
                ),
              ),
              const SizedBox(height: 12),
              PhoneField(controller: _phone, error: _errors.field('phone')),
              const SizedBox(height: 12),
              PasswordField(
                controller: _password,
                error: _errors.field('password'),
                newPassword: true,
                onSubmitted: _submit,
              ),
            ],
          ),
        ),
        const SizedBox(height: 20),
        PrimaryButton(
          label: 'إنشاء الحساب',
          loading: _busy,
          onPressed: _submit,
        ),
        const SizedBox(height: 16),
        Row(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            const Text('عندك حساب؟'),
            TextButton(
              onPressed: () => Navigator.of(context).pushReplacement(
                MaterialPageRoute<void>(
                  builder: (_) => LoginScreen(session: widget.session),
                ),
              ),
              child: const Text('سجّل دخولك'),
            ),
          ],
        ),
      ],
    );
  }
}
