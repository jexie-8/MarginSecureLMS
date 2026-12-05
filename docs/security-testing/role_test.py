"""Role functionality test: every role's functions (and some refusals) through the
firewall on the local stack. What it creates is removed again at the end.

  python role_test.py
"""
import json, os, secrets, sys
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
sys.dont_write_bytecode = True
from wstg_lib import Client, env_value
from run_wstg import png_bytes
import cleanup
import admin_mfa

PW = env_value('MARGIN_SEED_ADMIN_PASSWORD')
A = '/api/v1'
RES = []
made = {}
since = cleanup.db_now()
admin_mfa.prepare()

def chk(role, what, r, ok=(200, 201), note=''):
    passed = r.status in ok
    RES.append({'role': role, 'check': what, 'status': r.status, 'expected': list(ok), 'pass': passed})
    print(('PASS ' if passed else 'FAIL ') + f'{role:5} {what}: {r.status}' + ('' if passed else '  ' + r.text[:200]))
    return r

def data(r):
    j = r.json() or {}
    return j.get('data', j)

def login(email, role):
    c = Client('waf')
    chk(role, 'sign in', c.login(email, PW, enrol=False), (200,))
    if role in ('PA', 'UA', 'DA'):
        chk(role, 'denied: anything before MFA is set up', c.get(A + '/users'), (403,))
        chk(role, 'set up MFA', c.enrol_mfa(email, PW), (200,))
        chk(role, 'denied: switching MFA off', c.delete(A + '/mfa', json_body={'password': PW}), (403,))
    m = chk(role, 'own profile (/me)', c.get(A + '/me'), (200,))
    d = data(m); c.me = d.get('user', d)
    return c

try:
    pa = login('admin@margin.test', 'PA')
    ua = login('university-admin@margin.test', 'UA')
    da = login('department-admin@margin.test', 'DA')
    le = login('lecturer@margin.test', 'LEC')
    ta = login('teaching-assistant@margin.test', 'TA')
    st = login('student@margin.test', 'STU')
    uni = ua.me['university_id']; dept = da.me['department_id']
    tag = secrets.token_hex(3).upper()
    tmp_pw = 'Aa1!' + secrets.token_urlsafe(18)

    # Platform administrator
    r = chk('PA', 'create university', pa.post(A + '/universities', {'name': 'Role Test University', 'code': 'RT' + tag}))
    made['university'] = data(r).get('id')
    chk('PA', 'edit university', pa.put(A + f"/universities/{made['university']}", {'name': 'Role Test University 2'}), (200,))
    chk('PA', 'list users', pa.get(A + '/users'), (200,))
    chk('PA', 'view audit log', pa.get(A + '/audit-logs'), (200,))
    chk('PA', 'view system settings', pa.get(A + '/system-settings'), (200,))
    chk('PA', 'denied: student submissions', pa.get(A + '/submissions'), (403,))
    chk('PA', 'denied: grades', pa.get(A + '/grades'), (403,))

    # University administrator
    r = chk('UA', 'create department', ua.post(A + '/departments', {'university_id': uni, 'name': 'Role Test Dept', 'code': 'RTD' + tag}))
    made['department'] = data(r).get('id')
    r = chk('UA', 'create programme', ua.post(A + '/programs', {'university_id': uni, 'name': 'Role Test Programme', 'code': 'RTP' + tag}))
    made['program'] = data(r).get('id')
    r = chk('UA', 'create user account', ua.post(A + '/users', {'name': 'Role Test Student', 'email': f'roletest-{tag.lower()}@margin.test', 'password': tmp_pw, 'role': 'student', 'university_id': uni, 'department_id': dept}))
    made['user'] = data(r).get('id')
    chk('UA', 'suspend that account', ua.put(A + f"/users/{made['user']}", {'account_status': 'suspended'}), (200,))
    chk('UA', 'reactivate that account', ua.put(A + f"/users/{made['user']}", {'account_status': 'active'}), (200,))
    chk('UA', 'university announcement', ua.post(A + '/announcements', {'university_id': uni, 'title': 'Role test notice', 'body': 'Test', 'published': True}))
    chk('UA', 'university calendar event', ua.post(A + '/calendar', {'university_id': uni, 'title': 'Role test event', 'starts_at': '2027-01-10T10:00:00Z', 'visibility': 'university'}))
    chk('UA', 'denied: system settings', ua.get(A + '/system-settings'), (403,))
    chk('UA', 'denied: private grades', ua.get(A + '/grades'), (403,))

    # Department administrator
    r = chk('DA', 'create course', da.post(A + '/courses', {'name': 'Role Test Course', 'code': 'RTC' + tag}))
    made['course'] = data(r).get('id')
    chk('DA', 'edit course', da.put(A + f"/courses/{made['course']}", {'description': 'Edited'}), (200,))
    r = chk('DA', 'assign lecturer to course', da.post(A + '/course-staff', {'course_id': made['course'], 'user_id': le.me['id']}))
    made['staff'] = data(r).get('id')
    r = chk('DA', 'enrol a student', da.post(A + '/enrollments', {'course_id': made['course'], 'student_id': made['user']}))
    made['enrollment'] = data(r).get('id')
    chk('DA', 'withdraw the enrolment', da.request('PATCH', A + f"/enrollments/{made['enrollment']}", json_body={'status': 'withdrawn'}), (200,))
    chk('DA', 'remove course staff', da.delete(A + f"/course-staff/{made['staff']}"), (200, 204))
    chk('DA', 'list department users', da.get(A + '/users'), (200,))
    chk('DA', 'denied: create university', da.post(A + '/universities', {'name': 'x', 'code': 'x' + tag}), (403,))
    chk('DA', 'denied: audit log', da.get(A + '/audit-logs'), (403,))

    # Lecturer
    courses = data(le.get(A + '/courses?per_page=100'))
    sec = next(c for c in courses if c['code'] == 'SEC101')['id']
    chk('LEC', 'list own courses', le.get(A + '/courses'), (200,))
    chk('LEC', 'create assignment', r := le.post(A + '/assignments', {'course_id': sec, 'title': 'Role test assignment ' + tag, 'description': 'Test', 'max_score': 100, 'due_at': '2027-01-20T21:59:00Z'}))
    made['assignment'] = data(r).get('id')
    chk('LEC', 'publish assignment', le.post(A + f"/assignments/{made['assignment']}/publish"), (200,))
    r = chk('LEC', 'upload course material', le.request('POST', A + '/materials', files={'file': ('slide.png', 'image/png', png_bytes())}, fields={'course_id': sec, 'title': 'Role test material', 'published': '1'}))
    mat = data(r).get('id')
    chk('LEC', 'course announcement', le.post(A + '/announcements', {'course_id': sec, 'title': 'Role test course notice', 'body': 'Test', 'published': True}))
    chk('LEC', 'course calendar event', le.post(A + '/calendar', {'course_id': sec, 'title': 'Role test lab', 'starts_at': '2027-01-11T10:00:00Z', 'visibility': 'course'}))
    r = chk('LEC', 'create attendance session', le.post(A + '/attendance/sessions', {'course_id': sec, 'title': 'Role test session', 'held_at': '2026-12-04T10:00:00Z'}))
    ses = data(r).get('id')
    chk('LEC', 'record attendance', le.put(A + f'/attendance/sessions/{ses}/records', {'records': [{'student_id': st.me['id'], 'status': 'present'}]}), (200,))

    # Student, part 1
    chk('STU', 'view enrolled courses', st.get(A + '/courses'), (200,))
    chk('STU', 'view assignments', st.get(A + '/assignments'), (200,))
    chk('STU', 'view materials', st.get(A + '/materials'), (200,))
    chk('STU', 'download material', st.get(A + f'/materials/{mat}/download'), (200,))
    r = chk('STU', 'submit assignment with file', st.request('POST', A + f"/assignments/{made['assignment']}/submissions", files={'files[]': ('work.png', 'image/png', png_bytes())}, fields={'content': 'Role test'}))
    sub = data(r).get('id')

    # Teaching assistant
    chk('TA', 'view course submissions', ta.get(A + '/submissions'), (200,))
    chk('TA', 'open the submission', ta.get(A + f'/submissions/{sub}'), (200,))
    r = chk('TA', 'grade the submission', ta.put(A + f'/submissions/{sub}/grade', {'score': 70, 'feedback': 'Good'}))
    gr = data(r).get('id')
    chk('TA', 'record attendance', ta.put(A + f'/attendance/sessions/{ses}/records', {'records': [{'student_id': st.me['id'], 'status': 'late'}]}), (200,))
    chk('TA', 'denied: publish grade', ta.post(A + f'/grades/{gr}/publish'), (403,))
    chk('TA', 'denied: user list', ta.get(A + '/users'), (403,))
    chk('STU', 'denied: unpublished grade', st.get(A + f'/grades/{gr}'), (403, 404))

    chk('LEC', 'publish grade', le.post(A + f'/grades/{gr}/publish'), (200,))
    chk('LEC', 'change published grade without reason refused', le.put(A + f'/submissions/{sub}/grade', {'score': 80}), (422,))
    chk('LEC', 'change published grade with reason', le.put(A + f'/submissions/{sub}/grade', {'score': 80, 'feedback': 'Re-marked', 'change_reason': 'Marking error'}), (200,))
    chk('LEC', 'course grade summary', le.get(A + f'/courses/{sec}/grade-summary'), (200,))
    chk('LEC', 'export grades CSV', le.get(A + f'/courses/{sec}/grades.csv'), (200,))
    chk('LEC', 'denied: user list', le.get(A + '/users'), (403,))

    # Student, part 2
    chk('STU', 'view published grade', st.get(A + f'/grades/{gr}'), (200,))
    chk('STU', 'view attendance', st.get(A + '/attendance'), (200,))
    chk('STU', 'view announcements', st.get(A + '/announcements'), (200,))
    chk('STU', 'view calendar', st.get(A + '/calendar'), (200,))
    chk('STU', 'view notifications', st.get(A + '/notifications'), (200,))
    chk('STU', 'search', st.get(A + '/search?q=Security'), (200,))
    chk('STU', 'edit own profile', st.put(A + '/profile', {'name': 'Demo Student'}), (200,))
    chk('STU', 'download own data', st.post(A + '/profile/export', {'password': PW}), (200,))
    chk('STU', 'list own sessions', st.get(A + '/sessions'), (200,))
    chk('STU', 'denied: create course', st.post(A + '/courses', {'name': 'x', 'code': 'x' + tag}), (403,))
    chk('STU', 'denied: user list', st.get(A + '/users'), (403,))
    for role, c in [('PA', pa), ('UA', ua), ('DA', da), ('LEC', le), ('TA', ta), ('STU', st)]:
        chk(role, 'sign out', c.post(A + '/logout'), (200, 204))
        chk(role, 'session unusable after sign out', c.get(A + '/me'), (401,))
finally:
    print(cleanup.cleanup(since))
    i = lambda k: int(made.get(k) or 0)
    for sql in [f"delete from enrollments where course_id={i('course')}",
                f"delete from course_staff where course_id={i('course')}",
                f"delete from assignments where id={i('assignment')}",
                f"delete from courses where id={i('course')}",
                f"delete from users where id={i('user')}",
                f"delete from programs where id={i('program')}",
                f"delete from departments where id={i('department')}",
                f"delete from universities where id={i('university')}"]:
        try:
            cleanup._psql(sql + ';')
        except Exception as e:
            print('left behind:', sql, str(e)[:200])
    json.dump(RES, open(os.path.join(HERE, 'results-roles.json'), 'w'), indent=1)
    print(sum(x['pass'] for x in RES), 'of', len(RES), 'passed')
