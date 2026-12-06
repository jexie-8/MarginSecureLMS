import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:provider/provider.dart';

import '../../core/auth/session_controller.dart';
import '../../shared/app_widgets.dart';
import '../dashboard/dashboard_page.dart';
import '../resources/resource_page.dart';
import '../settings/settings_pages.dart';
import '../settings/system_settings_page.dart';
import '../learning/learning_pages.dart';

class _Destination {
  const _Destination(this.section, this.label, this.icon);
  final String section, label;
  final IconData icon;
}

class AppShell extends StatefulWidget {
  const AppShell({super.key, required this.section});
  final String section;

  @override
  State<AppShell> createState() => _AppShellState();
}

class _AppShellState extends State<AppShell> {
  bool _collapsed = false;

  /// Navigation per role, following the role-permission matrix in the design
  /// document. The API enforces the same rules; this only hides what a role
  /// cannot use.
  List<_Destination> _destinations(String role) {
    const dashboard = _Destination(
      'dashboard',
      'Dashboard',
      Icons.dashboard_outlined,
    );
    const users = _Destination('users', 'Users', Icons.people_outline);
    const structure = _Destination(
      'academic-structure',
      'Academic structure',
      Icons.account_balance_outlined,
    );
    const courses = _Destination(
      'courses',
      'Courses',
      Icons.menu_book_outlined,
    );
    const enrollments = _Destination(
      'enrollments',
      'Enrollments',
      Icons.how_to_reg_outlined,
    );
    const courseStaff = _Destination(
      'course-staff',
      'Course staff',
      Icons.group_work_outlined,
    );
    const materials = _Destination(
      'materials',
      'Materials',
      Icons.folder_outlined,
    );
    const announcements = _Destination(
      'announcements',
      'Announcements',
      Icons.campaign_outlined,
    );
    const calendar = _Destination(
      'calendar',
      'Calendar',
      Icons.calendar_month_outlined,
    );
    const notifications = _Destination(
      'notifications',
      'Notifications',
      Icons.notifications_outlined,
    );
    const search = _Destination('search', 'Search', Icons.search);
    const dataTools = _Destination(
      'data-tools',
      'Import / export',
      Icons.swap_vert_circle_outlined,
    );
    const settings = _Destination(
      'settings',
      'Settings',
      Icons.settings_outlined,
    );

    if (role == 'platform_admin') {
      // Accounts, institutions, system settings and the security audit log;
      // no access to course content, enrolments or academic records.
      return const [
        dashboard,
        users,
        structure,
        _Destination('audit-logs', 'Audit logs', Icons.shield_outlined),
        _Destination('system-settings', 'System settings', Icons.tune_outlined),
        announcements,
        calendar,
        notifications,
        dataTools,
        settings,
      ];
    }
    if (role == 'university_admin' ||
        role == 'administrator' ||
        role == 'admin') {
      return const [
        dashboard,
        users,
        structure,
        enrollments,
        courseStaff,
        materials,
        announcements,
        calendar,
        notifications,
        search,
        dataTools,
        settings,
      ];
    }
    if (role == 'department_admin') {
      return const [
        dashboard,
        users,
        courses,
        enrollments,
        courseStaff,
        materials,
        announcements,
        calendar,
        notifications,
        search,
        dataTools,
        settings,
      ];
    }
    if (role == 'instructor' ||
        role == 'lecturer' ||
        role == 'teaching_assistant') {
      return const [
        dashboard,
        courses,
        _Destination('assignments', 'Assignments', Icons.assignment_outlined),
        _Destination('submissions', 'Submissions', Icons.inventory_2_outlined),
        _Destination('grading', 'Grading', Icons.rate_review_outlined),
        materials,
        announcements,
        _Destination('attendance', 'Attendance', Icons.fact_check_outlined),
        calendar,
        notifications,
        search,
        _Destination('data-tools', 'Export grades', Icons.download_outlined),
        settings,
      ];
    }
    return const [
      dashboard,
      _Destination('courses', 'My courses', Icons.menu_book_outlined),
      _Destination('assignments', 'Assignments', Icons.assignment_outlined),
      _Destination('grades', 'Grades', Icons.bar_chart_outlined),
      materials,
      announcements,
      _Destination('attendance', 'Attendance', Icons.fact_check_outlined),
      calendar,
      notifications,
      search,
      settings,
    ];
  }

  @override
  Widget build(BuildContext context) {
    final user = context.watch<SessionController>().user!;
    final destinations = _destinations(user.role);
    final requestedSection = widget.section == 'profile'
        ? 'settings'
        : widget.section;
    final allowed = destinations.any(
      (item) => item.section == requestedSection,
    );
    final active = destinations.indexWhere(
      (item) => item.section == requestedSection,
    );
    final page = !allowed
        ? const Center(
            child: Text('You do not have permission to view this page.'),
          )
        : requestedSection == 'dashboard'
        ? const DashboardPage()
        : requestedSection == 'academic-structure'
        ? const AcademicStructurePage()
        : requestedSection == 'settings'
        ? const ProfilePage()
        : requestedSection == 'system-settings'
        ? const SystemSettingsPage()
        : const [
            'materials',
            'announcements',
            'attendance',
            'calendar',
            'notifications',
            'search',
            'data-tools',
          ].contains(requestedSection)
        ? LearningToolPage(section: requestedSection)
        : ResourcePage(section: requestedSection);
    final width = MediaQuery.sizeOf(context).width;
    if (width < 760) {
      return _MobileShell(
        destinations: destinations,
        active: active,
        page: page,
      );
    }

    final canExpand = width >= 1000;
    final extended = canExpand && !_collapsed;
    return Scaffold(
      body: Row(
        // Stretch, so a short page starts at the top: centred, its scroll
        // view shrank to the content and sat in the middle of the window.
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          ScrollableNavigationRail(
            contentHeight: 118 + (destinations.length * 56),
            rail: NavigationRail(
              extended: extended,
              minWidth: 100,
              minExtendedWidth: 248,
              selectedIndex: active < 0 ? 0 : active,
              onDestinationSelected: (index) =>
                  context.go('/app/${destinations[index].section}'),
              leading: Padding(
                padding: const EdgeInsets.fromLTRB(10, 18, 10, 22),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    MarginLogo(compact: !extended, light: true),
                    if (canExpand) ...[
                      const SizedBox(width: 4),
                      IconButton(
                        tooltip: extended
                            ? 'Collapse sidebar'
                            : 'Expand sidebar',
                        onPressed: () =>
                            setState(() => _collapsed = !_collapsed),
                        color: const Color(0xFFAEBECD),
                        iconSize: 19,
                        padding: EdgeInsets.zero,
                        constraints: const BoxConstraints.tightFor(
                          width: 32,
                          height: 32,
                        ),
                        icon: Icon(
                          extended
                              ? Icons.keyboard_double_arrow_left
                              : Icons.keyboard_double_arrow_right,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              destinations: destinations
                  .map(
                    (item) => NavigationRailDestination(
                      icon: Icon(item.icon),
                      selectedIcon: Icon(item.icon),
                      label: Text(item.label),
                    ),
                  )
                  .toList(),
            ),
          ),
          Expanded(
            child: SingleChildScrollView(
              padding: const EdgeInsets.fromLTRB(24, 12, 24, 24),
              child: Center(
                child: ConstrainedBox(
                  constraints: const BoxConstraints(maxWidth: 1450),
                  child: page,
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _MobileShell extends StatelessWidget {
  const _MobileShell({
    required this.destinations,
    required this.active,
    required this.page,
  });
  final List<_Destination> destinations;
  final int active;
  final Widget page;

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(title: const MarginLogo()),
    drawer: NavigationDrawer(
      selectedIndex: active < 0 ? null : active,
      onDestinationSelected: (index) {
        Navigator.pop(context);
        context.go('/app/${destinations[index].section}');
      },
      children: [
        const Padding(
          padding: EdgeInsets.fromLTRB(20, 26, 20, 12),
          child: Text(
            'NAVIGATION',
            style: TextStyle(
              fontSize: 11,
              fontWeight: FontWeight.w700,
              letterSpacing: 1.3,
            ),
          ),
        ),
        ...destinations.map(
          (item) => NavigationDrawerDestination(
            icon: Icon(item.icon),
            label: Text(item.label),
          ),
        ),
      ],
    ),
    body: SingleChildScrollView(padding: const EdgeInsets.all(16), child: page),
  );
}
