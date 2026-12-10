import 'package:flutter/material.dart';

import 'app.dart';
import 'core/api/api_client.dart';
import 'core/config.dart';
import 'core/token_store.dart';

void main() {
  runApp(
    TeryaqMarketApp(
      api: ApiClient(baseUrl: apiBaseUrl(), tokens: SecureTokenStore()),
    ),
  );
}
