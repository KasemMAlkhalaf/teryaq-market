import 'package:flutter/material.dart';

import '../../core/api/api_client.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../auth/auth_widgets.dart';
import '../auth/verify_phone_screen.dart';

/// The signed-in user's profile: name, number (and its confirmation), sign out.
class AccountScreen extends StatelessWidget {
  const AccountScreen({super.key, required this.session});

  final SessionController session;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('حسابي')),
      body: ListenableBuilder(
        listenable: session,
        builder: (context, _) {
          final user = session.user;
          if (user == null) {
            return const Center(child: Text('لست مسجّلاً الدخول.'));
          }
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Card(
                child: Column(
                  children: [
                    ListTile(
                      leading: const Icon(Icons.person_outline),
                      title: const Text('الاسم'),
                      subtitle: Text(user.name),
                      trailing: IconButton(
                        tooltip: 'تعديل الاسم',
                        icon: const Icon(Icons.edit_outlined),
                        onPressed: () => _editName(context, user.name),
                      ),
                    ),
                    const Divider(height: 1),
                    ListTile(
                      leading: const Icon(Icons.phone_iphone),
                      title: const Text('رقم الموبايل'),
                      subtitle: Text(
                        user.localPhone,
                        textDirection: TextDirection.ltr,
                        textAlign: TextAlign.start,
                      ),
                      trailing: user.phoneVerified
                          ? const Chip(
                              avatar: Icon(
                                Icons.verified,
                                color: BrandColors.primary,
                                size: 18,
                              ),
                              label: Text('مؤكَّد'),
                            )
                          : FilledButton.tonal(
                              onPressed: () => Navigator.of(context).push(
                                MaterialPageRoute<void>(
                                  builder: (_) =>
                                      VerifyPhoneScreen(session: session),
                                ),
                              ),
                              child: const Text('أكّد رقمك'),
                            ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 24),
              OutlinedButton.icon(
                style: OutlinedButton.styleFrom(
                  foregroundColor: BrandColors.danger,
                  minimumSize: const Size.fromHeight(48),
                ),
                icon: const Icon(Icons.logout),
                label: const Text('تسجيل الخروج'),
                onPressed: () async {
                  await session.logout();
                  if (context.mounted) Navigator.of(context).pop();
                },
              ),
            ],
          );
        },
      ),
    );
  }

  Future<void> _editName(BuildContext context, String current) =>
      showDialog<void>(
        context: context,
        builder: (_) => _NameDialog(session: session, current: current),
      );
}

/// Owns its text controller, so it lives exactly as long as the dialog
/// (including its closing animation).
class _NameDialog extends StatefulWidget {
  const _NameDialog({required this.session, required this.current});

  final SessionController session;
  final String current;

  @override
  State<_NameDialog> createState() => _NameDialogState();
}

class _NameDialogState extends State<_NameDialog> {
  late final _name = TextEditingController(text: widget.current);
  String? _error;
  bool _busy = false;

  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    setState(() => _busy = true);
    try {
      await widget.session.updateName(_name.text.trim());
      if (mounted) Navigator.of(context).pop();
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.field('name') ?? e.message);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('تعديل الاسم'),
    content: TextField(
      controller: _name,
      autofocus: true,
      onSubmitted: (_) => _save(),
      decoration: fieldDecoration('الاسم', error: _error),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.of(context).pop(),
        child: const Text('إلغاء'),
      ),
      FilledButton(onPressed: _busy ? null : _save, child: const Text('حفظ')),
    ],
  );
}
