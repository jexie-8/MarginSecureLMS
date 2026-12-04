import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../core/app_config.dart';
import '../../core/errors/app_exception.dart';
import '../../core/network/api_client.dart';
import '../../shared/app_widgets.dart';

/// Platform settings (platform administrators only). The server holds the
/// list of settings, their bounds and the audit trail; this page shows the
/// current values and sends back the ones that were changed.
class SystemSettingsPage extends StatefulWidget {
  const SystemSettingsPage({super.key});

  @override
  State<SystemSettingsPage> createState() => _SystemSettingsPageState();
}

class _SystemSettingsPageState extends State<SystemSettingsPage> {
  bool loading = true;
  bool saving = false;
  String? error;
  List<Map<String, dynamic>> settings = [];
  final Map<String, TextEditingController> numbers = {};
  final Map<String, bool> switches = {};

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    for (final controller in numbers.values) {
      controller.dispose();
    }
    super.dispose();
  }

  void _apply(dynamic json) {
    settings = ((json as Map)['data'] as List? ?? const [])
        .whereType<Map>()
        .map((item) => Map<String, dynamic>.from(item))
        .toList();
    for (final setting in settings) {
      final key = setting['key'].toString();
      if (setting['type'] == 'bool') {
        switches[key] = setting['value'] == true;
      } else {
        (numbers[key] ??= TextEditingController()).text = '${setting['value']}';
      }
    }
  }

  Future<void> _load() async {
    try {
      _apply(
        await context.read<ApiClient>().get(
          '${AppConfig.apiPrefix}/system-settings',
        ),
      );
      error = null;
    } on AppException catch (problem) {
      error = problem.friendlyMessage;
    }
    if (mounted) setState(() => loading = false);
  }

  Future<void> _save() async {
    final values = <String, dynamic>{};
    for (final setting in settings) {
      final key = setting['key'].toString();
      if (setting['type'] == 'bool') {
        if (switches[key] != setting['value']) values[key] = switches[key];
      } else {
        final parsed = int.tryParse(numbers[key]!.text.trim());
        if (parsed == null) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text('${setting['label']} must be a whole number.'),
            ),
          );
          return;
        }
        if (parsed != setting['value']) values[key] = parsed;
      }
    }
    if (values.isEmpty) {
      showSuccess(context, 'Nothing to save.');
      return;
    }
    setState(() => saving = true);
    try {
      final json = await context.read<ApiClient>().put(
        '${AppConfig.apiPrefix}/system-settings',
        body: {'settings': values},
      );
      if (!mounted) return;
      setState(() => _apply(json));
      showSuccess(context, 'Settings saved. The change is in the audit log.');
    } on AppException catch (problem) {
      if (mounted) showFailure(context, problem);
    }
    if (mounted) setState(() => saving = false);
  }

  @override
  Widget build(BuildContext context) {
    // The app shell already scrolls the page, so this must not be a scroll view
    // of its own: a ListView here has no height limit and draws nothing.
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const PageHeader(
          title: 'System settings',
          description:
              'Platform-wide security settings. Every change is recorded in the audit log.',
        ),
        if (loading)
          const Center(child: CircularProgressIndicator())
        else if (error != null)
          Text(
            error!,
            style: TextStyle(color: Theme.of(context).colorScheme.error),
          )
        else
          Card(
            child: Padding(
              padding: const EdgeInsets.all(24),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  for (final setting in settings) ...[
                    if (setting['type'] == 'bool')
                      SwitchListTile(
                        contentPadding: EdgeInsets.zero,
                        title: Text(setting['label'].toString()),
                        value: switches[setting['key']] ?? false,
                        onChanged: (value) =>
                            setState(() => switches[setting['key']] = value),
                      )
                    else
                      TextField(
                        controller: numbers[setting['key']],
                        keyboardType: TextInputType.number,
                        decoration: InputDecoration(
                          labelText: setting['label'].toString(),
                        ),
                      ),
                    const SizedBox(height: 16),
                  ],
                  Align(
                    alignment: Alignment.centerRight,
                    child: ElevatedButton.icon(
                      onPressed: saving ? null : _save,
                      icon: const Icon(Icons.save_outlined),
                      label: const Text('Save settings'),
                    ),
                  ),
                ],
              ),
            ),
          ),
      ],
    );
  }
}
