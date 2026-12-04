import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:margin_lms_frontend/core/network/api_client.dart';
import 'package:margin_lms_frontend/features/settings/system_settings_page.dart';
import 'package:provider/provider.dart';

void main() {
  testWidgets('system settings render inside the scrolling app shell', (
    tester,
  ) async {
    final api = ApiClient(
      client: MockClient(
        (_) async => http.Response(
          jsonEncode({
            'data': [
              {
                'key': 'audit_retention_days',
                'type': 'int',
                'label': 'Audit log retention (days)',
                'value': 365,
              },
            ],
          }),
          200,
          headers: {'content-type': 'application/json'},
        ),
      ),
    );

    await tester.pumpWidget(
      Provider<ApiClient>.value(
        value: api,
        child: const MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(child: SystemSettingsPage()),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(tester.takeException(), isNull);
    expect(find.text('Audit log retention (days)'), findsOneWidget);
    expect(find.text('Save settings'), findsOneWidget);
  });
}
