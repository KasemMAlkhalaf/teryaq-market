import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/session.dart';
import 'auth_widgets.dart';

/// Confirms the signed-in user's number with a 6-digit SMS code. A code is
/// sent as soon as the screen opens; resending waits for a short cooldown.
class VerifyPhoneScreen extends StatefulWidget {
  const VerifyPhoneScreen({super.key, required this.session});

  final SessionController session;

  @override
  State<VerifyPhoneScreen> createState() => _VerifyPhoneScreenState();
}

class _VerifyPhoneScreenState extends State<VerifyPhoneScreen> {
  static const _cooldown = 60;

  final _code = TextEditingController();
  FormErrors _errors = FormErrors();
  String? _info;
  String? _devCode;
  bool _busy = false;
  int _wait = 0;
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _send();
  }

  @override
  void dispose() {
    _timer?.cancel();
    _code.dispose();
    super.dispose();
  }

  Future<void> _send() async {
    try {
      final sent = await widget.session.api.sendPhoneCode();
      if (!mounted) return;
      setState(() {
        _info = sent.message;
        _devCode = sent.devCode;
        _errors = FormErrors();
      });
      _startCooldown(_cooldown);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _errors = FormErrors(e));
      if (e.code == 'code_cooldown') _startCooldown(_retryAfter(e));
    }
  }

  int _retryAfter(ApiException e) =>
      int.tryParse(e.field('retry_after') ?? '') ?? _cooldown;

  void _startCooldown(int seconds) {
    _timer?.cancel();
    setState(() => _wait = seconds);
    _timer = Timer.periodic(const Duration(seconds: 1), (t) {
      if (!mounted) return t.cancel();
      setState(() => _wait--);
      if (_wait <= 0) t.cancel();
    });
  }

  Future<void> _verify() async {
    if (_busy) return;
    setState(() {
      _busy = true;
      _errors = FormErrors();
    });
    try {
      await widget.session.verifyPhone(_code.text);
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(const SnackBar(content: Text('تم تأكيد رقمك')));
      Navigator.of(context).popUntil((r) => r.isFirst);
    } on ApiException catch (e) {
      if (mounted) setState(() => _errors = FormErrors(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final phone = widget.session.user?.localPhone ?? '';
    return AuthScaffold(
      title: 'تأكيد رقم الموبايل',
      subtitle: 'أدخل الرمز المرسل برسالة إلى $phone',
      children: [
        if (_errors.general case final message?)
          MessageBox(message)
        else if (_info case final info?)
          MessageBox(info, error: false),
        if (_devCode case final code?) DevCodeHint(code),
        CodeField(
          controller: _code,
          error: _errors.field('code'),
          onCompleted: _verify,
        ),
        const SizedBox(height: 20),
        PrimaryButton(label: 'تأكيد', loading: _busy, onPressed: _verify),
        const SizedBox(height: 8),
        TextButton(
          onPressed: _wait > 0 ? null : _send,
          child: Text(
            _wait > 0 ? 'إعادة الإرسال بعد $_wait ثانية' : 'إعادة إرسال الرمز',
          ),
        ),
        TextButton(
          onPressed: () => Navigator.of(context).popUntil((r) => r.isFirst),
          child: const Text('لاحقاً'),
        ),
      ],
    );
  }
}
