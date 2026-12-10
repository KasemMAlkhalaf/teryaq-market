import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../core/api/api_client.dart';
import '../../core/theme.dart';

/// Page frame for the sign-in screens: logo, title, a short line, the form.
class AuthScaffold extends StatelessWidget {
  const AuthScaffold({
    super.key,
    required this.title,
    required this.subtitle,
    required this.children,
  });

  final String title;
  final String subtitle;
  final List<Widget> children;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    return Scaffold(
      appBar: AppBar(backgroundColor: BrandColors.background),
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 440),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Image.asset(
                    'assets/images/logo.png',
                    height: 64,
                    excludeFromSemantics: true,
                  ),
                  const SizedBox(height: 12),
                  Semantics(
                    header: true,
                    child: Text(
                      title,
                      textAlign: TextAlign.center,
                      style: text.headlineSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: BrandColors.primaryDark,
                      ),
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    subtitle,
                    textAlign: TextAlign.center,
                    style: text.bodyMedium?.copyWith(
                      color: BrandColors.textMuted,
                    ),
                  ),
                  const SizedBox(height: 24),
                  ...children,
                ],
              ),
            ),
          ),
        ),
      ),
    );
  }
}

InputDecoration fieldDecoration(
  String label, {
  String? error,
  Widget? suffix,
}) => InputDecoration(
  labelText: label,
  errorText: error,
  errorMaxLines: 3,
  suffixIcon: suffix,
  filled: true,
  fillColor: BrandColors.surface,
  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
  enabledBorder: OutlineInputBorder(
    borderRadius: BorderRadius.circular(12),
    borderSide: const BorderSide(color: BrandColors.border),
  ),
);

/// Syrian mobile number. Typed left to right, whatever the page direction.
class PhoneField extends StatelessWidget {
  const PhoneField({super.key, required this.controller, this.error});

  final TextEditingController controller;
  final String? error;

  @override
  Widget build(BuildContext context) => TextField(
    controller: controller,
    keyboardType: TextInputType.phone,
    textDirection: TextDirection.ltr,
    textInputAction: TextInputAction.next,
    autofillHints: const [AutofillHints.telephoneNumber],
    inputFormatters: [
      FilteringTextInputFormatter.allow(RegExp(r'[0-9٠-٩+ ]')),
      LengthLimitingTextInputFormatter(16),
    ],
    decoration: fieldDecoration(
      'رقم الموبايل',
      error: error,
    ).copyWith(hintText: '09XX XXX XXX', hintTextDirection: TextDirection.ltr),
  );
}

class PasswordField extends StatefulWidget {
  const PasswordField({
    super.key,
    required this.controller,
    this.label = 'كلمة المرور',
    this.error,
    this.newPassword = false,
    this.onSubmitted,
  });

  final TextEditingController controller;
  final String label;
  final String? error;
  final bool newPassword;
  final VoidCallback? onSubmitted;

  @override
  State<PasswordField> createState() => _PasswordFieldState();
}

class _PasswordFieldState extends State<PasswordField> {
  bool _hidden = true;

  @override
  Widget build(BuildContext context) => TextField(
    controller: widget.controller,
    obscureText: _hidden,
    textDirection: TextDirection.ltr,
    autofillHints: [
      widget.newPassword ? AutofillHints.newPassword : AutofillHints.password,
    ],
    onSubmitted: (_) => widget.onSubmitted?.call(),
    decoration:
        fieldDecoration(
          widget.label,
          error: widget.error,
          suffix: IconButton(
            tooltip: _hidden ? 'إظهار كلمة المرور' : 'إخفاء كلمة المرور',
            icon: Icon(
              _hidden ? Icons.visibility_outlined : Icons.visibility_off,
            ),
            onPressed: () => setState(() => _hidden = !_hidden),
          ),
        ).copyWith(
          helperText: widget.newPassword
              ? '8 أحرف على الأقل، فيها حرف ورقم'
              : null,
        ),
  );
}

/// The 6-digit SMS code. Accepts Arabic-Indic digits too.
class CodeField extends StatelessWidget {
  const CodeField({
    super.key,
    required this.controller,
    this.error,
    this.onCompleted,
  });

  final TextEditingController controller;
  final String? error;
  final VoidCallback? onCompleted;

  @override
  Widget build(BuildContext context) => TextField(
    controller: controller,
    keyboardType: TextInputType.number,
    textAlign: TextAlign.center,
    textDirection: TextDirection.ltr,
    autofillHints: const [AutofillHints.oneTimeCode],
    style: const TextStyle(
      fontSize: 24,
      letterSpacing: 10,
      fontWeight: FontWeight.w700,
    ),
    inputFormatters: [
      FilteringTextInputFormatter.allow(RegExp(r'[0-9٠-٩]')),
      LengthLimitingTextInputFormatter(6),
    ],
    onChanged: (v) {
      if (v.length == 6) onCompleted?.call();
    },
    decoration: fieldDecoration('رمز التحقق', error: error),
  );
}

class PrimaryButton extends StatelessWidget {
  const PrimaryButton({
    super.key,
    required this.label,
    required this.onPressed,
    this.loading = false,
  });

  final String label;
  final VoidCallback? onPressed;
  final bool loading;

  @override
  Widget build(BuildContext context) => FilledButton(
    style: FilledButton.styleFrom(
      minimumSize: const Size.fromHeight(52),
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
      textStyle: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
    ),
    onPressed: loading ? null : onPressed,
    child: loading
        ? const SizedBox.square(
            dimension: 22,
            child: CircularProgressIndicator(
              strokeWidth: 2.5,
              color: Colors.white,
            ),
          )
        : Text(label),
  );
}

/// A general error (not tied to one field), or an info line.
class MessageBox extends StatelessWidget {
  const MessageBox(this.message, {super.key, this.error = true});

  final String message;
  final bool error;

  @override
  Widget build(BuildContext context) => Semantics(
    liveRegion: true,
    child: Container(
      padding: const EdgeInsets.all(12),
      margin: const EdgeInsets.only(bottom: 16),
      decoration: BoxDecoration(
        color: error ? const Color(0xFFFEF2F2) : const Color(0xFFECFDF5),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Text(
        message,
        style: TextStyle(
          color: error ? BrandColors.danger : BrandColors.primaryDark,
          fontWeight: FontWeight.w600,
        ),
      ),
    ),
  );
}

/// Local development only: shows the code the server would have sent by SMS.
class DevCodeHint extends StatelessWidget {
  const DevCodeHint(this.code, {super.key});

  final String code;

  @override
  Widget build(BuildContext context) => MessageBox(
    'وضع التطوير (بدون مزوّد رسائل): الرمز هو $code',
    error: false,
  );
}

/// Splits an [ApiException] into per-field messages and a general one.
class FormErrors {
  FormErrors([this._error]);

  final ApiException? _error;

  String? field(String name) => _error?.field(name);

  /// Shown above the form unless the error is only about fields.
  String? get general => _error == null || _error.code == 'validation_failed'
      ? null
      : _error.message;
}
