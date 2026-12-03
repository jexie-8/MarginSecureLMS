"""Draws the Margin LMS ERD (black and white, same style as the report's figure)
from the schema as implemented. Output: erd.png next to this script."""
import os
from PIL import Image, ImageDraw, ImageFont

S = 2  # supersampling factor
W, H = 1840, 1900
img = Image.new('RGB', (W * S, H * S), 'white')
d = ImageDraw.Draw(img)
FD = 'C:/Windows/Fonts/'
f_title = ImageFont.truetype(FD + 'arialbd.ttf', 30 * S)
f_sub = ImageFont.truetype(FD + 'arial.ttf', 13 * S)
f_head = ImageFont.truetype(FD + 'arialbd.ttf', 14 * S)
f_row = ImageFont.truetype(FD + 'arial.ttf', 12 * S)
f_sec = ImageFont.truetype(FD + 'arialbd.ttf', 11 * S)
f_card = ImageFont.truetype(FD + 'arialbd.ttf', 10 * S)
f_leg = ImageFont.truetype(FD + 'arialbd.ttf', 11 * S)

BW, HEAD, ROW = 320, 30, 21
X = [60, 520, 980, 1440]


def p(v):
    return int(round(v * S))


T = {}


def table(name, col, y, rows):
    x = X[col]
    h = HEAD + ROW * len(rows) + 8
    T[name] = (x, y, BW, h)
    d.rectangle([p(x), p(y), p(x + BW), p(y + h)], outline='black', width=p(2), fill='white')
    d.text((p(x + 10), p(y + 7)), name.upper(), font=f_head, fill='black')
    d.line([p(x), p(y + HEAD), p(x + BW), p(y + HEAD)], fill='black', width=p(1.5))
    for i, r in enumerate(rows):
        d.text((p(x + 10), p(y + HEAD + 5 + i * ROW)), r, font=f_row, fill='black')


def anchor(name, side, frac=0.5, offset=None):
    x, y, w, h = T[name]
    if side == 'top':
        return (x + w * frac, y)
    if side == 'bottom':
        return (x + w * frac, y + h)
    yy = y + (offset if offset is not None else h * frac)
    return (x, yy) if side == 'left' else (x + w, yy)


def circle(pt, label):
    r = 9
    cx, cy = pt
    d.ellipse([p(cx - r), p(cy - r), p(cx + r), p(cy + r)], outline='black', width=p(1.5), fill='white')
    bbox = d.textbbox((0, 0), label, font=f_card)
    tw, th = bbox[2] - bbox[0], bbox[3] - bbox[1]
    d.text((p(cx) - tw / 2, p(cy) - th / 2 - bbox[1]), label, font=f_card, fill='black')


def arrow_head(a, b):
    (x1, y1), (x2, y2) = a, b
    L = 9
    if abs(x2 - x1) > abs(y2 - y1):
        s = 1 if x2 > x1 else -1
        pts = [(x2, y2), (x2 - s * L, y2 - 5), (x2 - s * L, y2 + 5)]
    else:
        s = 1 if y2 > y1 else -1
        pts = [(x2, y2), (x2 - 5, y2 - s * L), (x2 + 5, y2 - s * L)]
    d.polygon([(p(a_), p(b_)) for a_, b_ in pts], fill='black')


def dashed(a, b, dash=7, gap=5):
    (x1, y1), (x2, y2) = a, b
    length = ((x2 - x1) ** 2 + (y2 - y1) ** 2) ** 0.5
    if length == 0:
        return
    dx, dy = (x2 - x1) / length, (y2 - y1) / length
    t = 0
    while t < length:
        e = min(t + dash, length)
        d.line([p(x1 + dx * t), p(y1 + dy * t), p(x1 + dx * e), p(y1 + dy * e)], fill='black', width=p(1.6))
        t += dash + gap


def edge(points, start='1', end='N', dash=False):
    """Orthogonal connector through the given points (parent first)."""
    for a, b in zip(points, points[1:]):
        if dash:
            dashed(a, b)
        else:
            d.line([p(a[0]), p(a[1]), p(b[0]), p(b[1])], fill='black', width=p(1.8))
    arrow_head(points[-2], points[-1])

    def along(a, b, dist):
        (x1, y1), (x2, y2) = a, b
        length = max(1, ((x2 - x1) ** 2 + (y2 - y1) ** 2) ** 0.5)
        return (x1 + (x2 - x1) / length * dist, y1 + (y2 - y1) / length * dist)

    circle(along(points[0], points[1], 16), start)
    circle(along(points[-1], points[-2], 22), end)


# ---------------------------------------------------------------- header
d.text((p(W / 2) - d.textlength('LEARNING MANAGEMENT SYSTEM — ENTITY RELATIONSHIP DIAGRAM', font=f_title) / 2, p(28)),
       'LEARNING MANAGEMENT SYSTEM — ENTITY RELATIONSHIP DIAGRAM', font=f_title, fill='black')
sub = 'Schema as implemented (Laravel migrations, PostgreSQL) • primary structural connectors shown'
d.text((p(W / 2) - d.textlength(sub, font=f_sub) / 2, p(70)), sub, font=f_sub, fill='#444444')
d.line([p(60), p(98), p(W - 60), p(98)], fill='black', width=p(2))
d.text((p(60), p(108)), 'PK  PRIMARY KEY      FK  FOREIGN KEY      1 → N  ONE-TO-MANY      1 → 1  ONE-TO-ONE      - - -  LOGICAL LINK',
       font=f_leg, fill='black')
d.text((p(60), p(126)), 'Secondary author / uploader / grader links and optional scope links are listed as FKs inside the tables to keep the connector paths readable.',
       font=f_sub, fill='#444444')


def section(label, x, y, x2):
    d.text((p(x), p(y)), label, font=f_sec, fill='#555555')
    tw = d.textlength(label, font=f_sec)
    d.line([p(x) + tw + p(10), p(y + 7), p(x2), p(y + 7)], fill='#cccccc', width=p(1))


section('ORGANIZATION & ACCESS', 60, 156, W - 60)
section('ACADEMIC CORE', 520, 560, W - 60)
section('LEARNING CONTENT & ASSESSMENT', 1440, 802, W - 60)
section('SECURITY & AUDIT', 60, 1196, 470)

# ---------------------------------------------------------------- tables
table('universities', 2, 180, ['university_id PK', 'name', 'code UNIQUE'])
table('users', 0, 180, ['user_id PK', 'university_id FK NULL', 'department_id FK NULL', 'email UNIQUE',
                        'role (one of six)', 'account_status', 'mfa_secret (encrypted)', 'mfa_confirmed_at'])
table('departments', 1, 320, ['department_id PK', 'university_id FK', 'name', 'code'])
table('programs', 3, 300, ['program_id PK', 'university_id FK', 'name', 'code'])
table('program_department', 2, 400, ['program_id PK/FK', 'department_id PK/FK', 'university_id FK'])
table('courses', 2, 584, ['course_id PK', 'university_id FK', 'department_id FK', 'code', 'name'])
table('course_program', 3, 584, ['course_id PK/FK', 'program_id PK/FK', 'university_id FK'])
table('course_staff', 1, 584, ['course_staff_id PK', 'course_id FK', 'user_id FK (lecturer / TA)'])
table('enrollments', 1, 720, ['enrollment_id PK', 'course_id FK', 'student_id FK', 'status'])
table('assignments', 2, 828, ['assignment_id PK', 'course_id FK', 'created_by FK', 'title', 'due_at', 'max_score', 'published_at'])
table('submissions', 2, 1095, ['submission_id PK', 'assignment_id FK', 'student_id FK', 'attempt_number', 'submitted_at'])
table('submission_files', 1, 1095, ['file_id PK', 'submission_id FK', 'path (private disk)', 'original_name', 'mime_type'])
table('grades', 2, 1300, ['grade_id PK', 'submission_id FK UNIQUE', 'graded_by FK', 'score', 'published_by FK', 'published_at'])
table('grade_revisions', 2, 1530, ['revision_id PK', 'grade_id FK', 'changed_by FK', 'reason', 'previous_score', 'new_score'])
table('course_materials', 3, 828, ['material_id PK', 'course_id FK', 'uploaded_by FK', 'path (private disk)', 'published_at'])
table('announcements', 3, 1010, ['announcement_id PK', 'university_id FK NULL', 'course_id FK NULL', 'created_by FK', 'published_at'])
table('calendar_events', 3, 1192, ['event_id PK', 'university_id FK NULL', 'course_id FK NULL', 'created_by FK', 'starts_at'])
table('attendance_sessions', 3, 1374, ['session_id PK', 'course_id FK', 'created_by FK', 'held_at'])
table('attendance_records', 3, 1534, ['record_id PK', 'session_id FK', 'student_id FK', 'status'])
table('sessions', 0, 430, ['session_id PK', 'user_id FK', 'ip_address', 'last_activity'])
table('personal_access_tokens', 0, 580, ['id PK', 'tokenable_id FK', 'token (hash)', 'expires_at'])
table('password_reset_tokens', 0, 730, ['email PK', 'token (hash)', 'created_at'])
table('lms_notifications', 0, 860, ['notification_id PK', 'user_id FK', 'title', 'read_at'])
table('audit_logs', 0, 1222, ['log_id PK', 'actor_id FK NULL', 'event', 'auditable_type', 'auditable_id',
                             'metadata', 'created_at (append-only)'])
table('audit_log_holds', 0, 1470, ['hold_id PK', 'audit_log_id FK UNIQUE', 'reason', 'created_by FK'])
table('system_settings', 0, 1630, ['key PK', 'value', 'updated_by FK'])

# ---------------------------------------------------------------- connectors
uL = T['users'][0]
# users → own records, along a bus on the left edge (like the original figure)
for i, child in enumerate(['sessions', 'personal_access_tokens', 'lms_notifications', 'audit_logs']):
    bx = uL - 16 - i * 9
    sy = T['users'][1] + 66 + i * 26
    ty = anchor(child, 'left', offset=48)[1]
    edge([(uL, sy), (bx, sy), (bx, ty), (uL, ty)])
# password reset tokens: logical link by e-mail
bx = uL - 16 - 4 * 9
sy = T['users'][1] + 66 + 4 * 26
ty = anchor('password_reset_tokens', 'left', offset=48)[1]
edge([(uL, sy), (bx, sy), (bx, ty), (uL, ty)], dash=True)

# users → course_staff / enrollments through the gutter on the right of users
uR = T['users'][0] + BW
for i, child in enumerate(['course_staff', 'enrollments']):
    bx = 420 + i * 14
    sy = T['users'][1] + T['users'][3] - 40 + i * 16
    ty = anchor(child, 'left', offset=52)[1]
    edge([(uR, sy), (bx, sy), (bx, ty), (X[1], ty)])

# universities → users (left), departments (down-left), programs (right), courses (gutter)
uni = T['universities']
edge([(uni[0], uni[1] + 46), (uR, uni[1] + 46)])
edge([(uni[0] + 40, uni[1] + uni[3]), (uni[0] + 40, 300), (X[1] + BW / 2, 300), (X[1] + BW / 2, T['departments'][1])])
edge([(uni[0] + BW, uni[1] + 46), (X[3] + BW / 2, uni[1] + 46), (X[3] + BW / 2, T['programs'][1])])
gx = X[2] + BW + 55
edge([(uni[0] + BW, uni[1] + 80), (gx, uni[1] + 80), (gx, T['courses'][1] + 52), (X[2] + BW, T['courses'][1] + 52)])

# departments → users (department_id), program_department, courses
dep = T['departments']
edge([(dep[0], dep[1] + 52), (470, dep[1] + 52), (470, T['users'][1] + 96), (uR, T['users'][1] + 96)])
edge([(dep[0] + BW, dep[1] + 120), (X[2], dep[1] + 120)])
edge([(dep[0] + BW - 40, dep[1] + dep[3]), (dep[0] + BW - 40, 540), (X[2] + 60, 540), (X[2] + 60, T['courses'][1])])

# programs → program_department, course_program
pro = T['programs']
edge([(pro[0], pro[1] + 140), (X[2] + BW, pro[1] + 140)])
edge([(pro[0] + BW - 60, pro[1] + pro[3]), (pro[0] + BW - 60, T['course_program'][1])])

# courses → course_program, course_staff, enrollments, assignments, content
cou = T['courses']
edge([(cou[0] + BW, cou[1] + 100), (X[3], cou[1] + 100)])
edge([(cou[0], cou[1] + 60), (X[1] + BW, cou[1] + 60)])
edge([(cou[0], cou[1] + 120), (X[1] + BW + 40, cou[1] + 120), (X[1] + BW + 40, T['enrollments'][1] + 60), (X[1] + BW, T['enrollments'][1] + 60)])
edge([(cou[0] + BW / 2, cou[1] + cou[3]), (cou[0] + BW / 2, T['assignments'][1])])
bus = X[2] + BW + 70
for i, child in enumerate(['course_materials', 'announcements', 'calendar_events', 'attendance_sessions']):
    ty = anchor(child, 'left', offset=74)[1]
    sx_off = cou[3] - 30 + i * 6
    if i == 0:
        edge([(cou[0] + BW, cou[1] + cou[3] - 26), (bus, cou[1] + cou[3] - 26), (bus, ty), (X[3], ty)])
    else:
        # branches share the bus from courses
        d.line([p(bus), p(T[['course_materials', 'announcements', 'calendar_events', 'attendance_sessions'][i - 1]][1] + 74), p(bus), p(ty)], fill='black', width=p(1.8))
        edge([(bus, ty), (bus + 1, ty), (X[3], ty)], start='1')

# assessment chain
edge([(X[2] + BW / 2, T['assignments'][1] + T['assignments'][3]), (X[2] + BW / 2, T['submissions'][1])])
edge([(X[2], T['submissions'][1] + 60), (X[1] + BW, T['submissions'][1] + 60)])
edge([(X[2] + BW / 2, T['submissions'][1] + T['submissions'][3]), (X[2] + BW / 2, T['grades'][1])], end='1')
edge([(X[2] + BW / 2, T['grades'][1] + T['grades'][3]), (X[2] + BW / 2, T['grade_revisions'][1])])
edge([(X[3] + BW / 2, T['attendance_sessions'][1] + T['attendance_sessions'][3]), (X[3] + BW / 2, T['attendance_records'][1])])
edge([(X[0] + BW / 2, T['audit_logs'][1] + T['audit_logs'][3]), (X[0] + BW / 2, T['audit_log_holds'][1])], end='1')

# ---------------------------------------------------------------- footer
d.line([p(60), p(H - 70), p(W - 60), p(H - 70)], fill='black', width=p(1.5))
d.text((p(60), p(H - 58)),
       'All 26 LMS tables are shown (framework-only tables such as cache, jobs and migrations are omitted). Junction tables make many-to-many relationships explicit.',
       font=f_sub, fill='#444444')
d.text((p(60), p(H - 38)),
       'university_id NULL on announcements and calendar events means platform-wide. Row-Level Security protects submissions, grades and grade_revisions; audit_logs is append-only.',
       font=f_sub, fill='#444444')

out = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'erd.png')
img.resize((W * 3 // 2, H * 3 // 2), Image.LANCZOS).save(out, optimize=True)
print(out)
