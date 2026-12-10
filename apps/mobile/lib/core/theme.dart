import 'package:flutter/material.dart';

/// Brand tokens (spec §7). Same values as packages/design-tokens, which the
/// web apps use; keep the two in step.
abstract final class BrandColors {
  static const primary = Color(0xFF087F5B);
  static const primaryDark = Color(0xFF064E3B);
  static const accent = Color(0xFF10B981);
  static const background = Color(0xFFF8FAFC);
  static const surface = Color(0xFFFFFFFF);
  static const text = Color(0xFF111827);
  static const textMuted = Color(0xFF6B7280);
  static const border = Color(0xFFE5E7EB);
  static const danger = Color(0xFFDC2626);
}

/// Cairo for every text style. (Passing ThemeData.light().textTheme as
/// `textTheme:` would bring Roboto back over `fontFamily`, so the text theme
/// is recoloured from the one ThemeData builds with Cairo.)
ThemeData buildTheme() {
  final scheme = ColorScheme.fromSeed(
    seedColor: BrandColors.primary,
    primary: BrandColors.primary,
    secondary: BrandColors.accent,
    surface: BrandColors.surface,
    error: BrandColors.danger,
  );
  final theme = ThemeData(
    useMaterial3: true,
    colorScheme: scheme,
    fontFamily: 'Cairo',
    scaffoldBackgroundColor: BrandColors.background,
    cardTheme: CardThemeData(
      color: BrandColors.surface,
      elevation: 0,
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: const BorderSide(color: BrandColors.border),
      ),
    ),
  );
  return theme.copyWith(
    textTheme: theme.textTheme.apply(
      bodyColor: BrandColors.text,
      displayColor: BrandColors.text,
    ),
  );
}
