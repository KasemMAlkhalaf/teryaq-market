import 'dart:async';

import 'package:flutter/material.dart';

import '../../core/theme.dart';

/// Screen 1 of the spec: logo, Arabic and English names, a loader.
class SplashScreen extends StatefulWidget {
  const SplashScreen({super.key, required this.next, required this.duration});

  final WidgetBuilder next;
  final Duration duration;

  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends State<SplashScreen> {
  Timer? _timer;

  @override
  void initState() {
    super.initState();
    _timer = Timer(widget.duration, () {
      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        PageRouteBuilder<void>(
          pageBuilder: (context, _, _) => widget.next(context),
          transitionsBuilder: (_, animation, _, child) =>
              FadeTransition(opacity: animation, child: child),
        ),
      );
    });
  }

  @override
  void dispose() {
    _timer?.cancel();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: BrandColors.surface,
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Image.asset(
              'assets/images/logo.png',
              width: 120,
              height: 120,
              excludeFromSemantics: true,
            ),
            const SizedBox(height: 12),
            const Text(
              'ترياق ماركت',
              style: TextStyle(
                fontSize: 34,
                fontWeight: FontWeight.w800,
                color: BrandColors.primaryDark,
              ),
            ),
            const Text(
              'TERYAQ MARKET',
              style: TextStyle(
                fontSize: 14,
                fontWeight: FontWeight.w700,
                letterSpacing: 5,
                color: BrandColors.primary,
              ),
            ),
            const SizedBox(height: 32),
            const SizedBox.square(
              dimension: 28,
              child: CircularProgressIndicator(
                strokeWidth: 3,
                color: BrandColors.accent,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
