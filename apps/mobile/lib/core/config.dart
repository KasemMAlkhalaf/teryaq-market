import 'package:flutter/foundation.dart';

/// Where the app finds the Teryaq Market API.
///
/// `--dart-define=API_URL=...` wins. Otherwise the Android emulator reaches
/// the host computer at 10.0.2.2, and iOS simulator / web use 127.0.0.1. A
/// real phone needs the computer's LAN address passed as API_URL.
String apiBaseUrl() {
  const fromEnv = String.fromEnvironment('API_URL');
  if (fromEnv.isNotEmpty) return fromEnv;
  if (!kIsWeb && defaultTargetPlatform == TargetPlatform.android) {
    return 'http://10.0.2.2:8100/api/v1';
  }
  return 'http://127.0.0.1:8100/api/v1';
}

/// The customer website, for shared product links (`--dart-define=WEB_URL`).
String webBaseUrl() {
  const fromEnv = String.fromEnvironment('WEB_URL');
  return fromEnv.isNotEmpty ? fromEnv : 'http://localhost:3000';
}
