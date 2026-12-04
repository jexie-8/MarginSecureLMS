import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:margin_lms_frontend/core/network/api_client.dart';
import 'package:margin_lms_frontend/features/resources/submit_work.dart';
import 'package:provider/provider.dart';

void main() {
  // The dialog keeps building while it animates closed, so its text controller
  // must outlive showDialog's future. Disposing it too early crashed the app.
  testWidgets('closing the submit dialog does not use a disposed controller', (
    tester,
  ) async {
    final api = ApiClient(
      client: MockClient((_) async => http.Response('{}', 201)),
    );

    await tester.pumpWidget(
      Provider<ApiClient>.value(
        value: api,
        child: MaterialApp(
          home: Scaffold(
            body: Builder(
              builder: (context) => TextButton(
                onPressed: () =>
                    submitAssignmentWork(context, {'id': 1, 'title': 'Essay'}),
                child: const Text('Open'),
              ),
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Open'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField), 'My answer');
    await tester.tap(find.text('Cancel'));
    await tester.pumpAndSettle();

    expect(tester.takeException(), isNull);
    expect(find.byType(AlertDialog), findsNothing);
  });
}
