import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:margin_lms_frontend/core/auth/session_controller.dart';
import 'package:margin_lms_frontend/core/auth/token_store.dart';
import 'package:margin_lms_frontend/core/cache/app_cache.dart';
import 'package:margin_lms_frontend/core/models/app_user.dart';
import 'package:margin_lms_frontend/core/network/api_client.dart';
import 'package:margin_lms_frontend/core/theme/theme_controller.dart';
import 'package:margin_lms_frontend/main.dart';
import 'package:qr_flutter/qr_flutter.dart';
import 'package:shared_preferences/shared_preferences.dart';

http.Response _json(Object body) => http.Response(
  jsonEncode(body),
  200,
  headers: {'content-type': 'application/json'},
);

void main() {
  test('only the three administrator roles must use MFA', () {
    AppUser user(String role) =>
        AppUser(id: 1, name: 'A', email: 'a@example.test', role: role);
    for (final role in [
      'platform_admin',
      'university_admin',
      'department_admin',
    ]) {
      expect(user(role).mustEnrolMfa, isTrue, reason: role);
    }
    for (final role in ['lecturer', 'teaching_assistant', 'student']) {
      expect(user(role).mustEnrolMfa, isFalse, reason: role);
    }
  });

  testWidgets('an administrator without MFA is held on the setup page', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(1200, 1600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    SharedPreferences.setMockInitialValues({});
    final prefs = await SharedPreferences.getInstance();
    final api = ApiClient(
      client: MockClient((request) async {
        if (request.url.path.endsWith('/mfa/setup')) {
          return _json({
            'secret': 'JBSWY3DPEHPK3PXP',
            'otpauth_url':
                'otpauth://totp/Margin%20LMS:x?secret=JBSWY3DPEHPK3PXP',
          });
        }
        return _json({
          'user': {
            'id': 1,
            'name': 'Admin',
            'email': 'admin@example.test',
            'role': 'platform_admin',
            'mfa_enabled': false,
          },
        });
      }),
    );
    final cache = AppCache(prefs);
    final session = SessionController(api, cache, tokenStore: _MemoryTokens());

    await tester.pumpWidget(
      MarginApp(
        session: session,
        theme: ThemeController(prefs),
        cache: cache,
        api: api,
      ),
    );
    await tester.pumpAndSettle();

    expect(find.text('Set up two-step sign-in'), findsOneWidget);

    await tester.tap(find.text('Set up authenticator'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField), 'Password!123');
    await tester.tap(find.text('Start setup'));
    await tester.pumpAndSettle();

    expect(find.byType(QrImageView), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}

class _MemoryTokens extends TokenStore {
  @override
  Future<String?> read() async => 'token';
  @override
  Future<void> clear() async {}
}
