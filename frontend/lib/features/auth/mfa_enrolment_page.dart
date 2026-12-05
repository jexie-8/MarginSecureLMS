import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/auth/session_controller.dart';
import '../../core/errors/app_exception.dart';
import '../settings/settings_pages.dart';

/// Where an administrator without a second factor lands. The server refuses
/// everything else until one is set up, so this page offers only that and
/// signing out.
class MfaEnrolmentPage extends StatefulWidget {
  const MfaEnrolmentPage({super.key});

  @override
  State<MfaEnrolmentPage> createState() => _MfaEnrolmentPageState();
}

class _MfaEnrolmentPageState extends State<MfaEnrolmentPage> {
  String? error;

  Future<void> _setUp() async {
    final session = context.read<SessionController>();
    setState(() => error = null);
    await showDialog<bool>(
      context: context,
      barrierDismissible: false,
      builder: (_) => const MfaSetupDialog(enabled: false),
    );
    // Ask the server: once MFA is confirmed the router moves on by itself.
    try {
      await session.refreshUser();
    } on AppException catch (e) {
      if (mounted) setState(() => error = e.friendlyMessage);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 480),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(28),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        Icons.phonelink_lock_outlined,
                        size: 48,
                        color: theme.colorScheme.primary,
                      ),
                      const SizedBox(height: 16),
                      Text(
                        'Set up two-step sign-in',
                        textAlign: TextAlign.center,
                        style: theme.textTheme.headlineSmall,
                      ),
                      const SizedBox(height: 10),
                      const Text(
                        'Administrator accounts must use an authenticator app. '
                        'You can use Margin once it is set up.',
                        textAlign: TextAlign.center,
                      ),
                      if (error != null) ...[
                        const SizedBox(height: 12),
                        Text(
                          error!,
                          style: TextStyle(color: theme.colorScheme.error),
                        ),
                      ],
                      const SizedBox(height: 22),
                      ElevatedButton.icon(
                        onPressed: _setUp,
                        icon: const Icon(Icons.qr_code_2),
                        label: const Text('Set up authenticator'),
                      ),
                      const SizedBox(height: 8),
                      TextButton(
                        onPressed: () =>
                            context.read<SessionController>().logout(),
                        child: const Text('Sign out'),
                      ),
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
