"""Lets the test scripts sign in as administrators, who must use MFA.

prepare() sets the administrators' real enrolment aside (the stored values,
still encrypted), so each run enrols them afresh through the API, and puts the
original values back when the script ends. The authenticator app you enrolled
for the demo keeps working afterwards.
"""
import atexit
import base64
import hashlib
import hmac
import json
import os
import struct
import tempfile
import time

import cleanup

ROLES = "('platform_admin', 'university_admin', 'department_admin')"
SECRETS = {}     # email -> TOTP secret enrolled during this run
_USED = {}       # email -> time steps already accepted (a code works once)
SAVE = os.path.join(tempfile.gettempdir(), 'margin-admin-mfa-saved.json')


def _literal(value):
    return 'null' if value is None else "'" + value.replace("'", "''") + "'"


def restore():
    if not os.path.exists(SAVE):
        return
    with open(SAVE, encoding='utf-8') as f:
        rows = json.load(f)
    for row in rows:
        cleanup._psql(
            f"update users set mfa_secret = {_literal(row['mfa_secret'])}, "
            f"mfa_recovery_codes = {_literal(row['mfa_recovery_codes'])}, "
            f"mfa_confirmed_at = {_literal(row['mfa_confirmed_at'])} where id = {int(row['id'])};")
    os.remove(SAVE)
    print(f'Administrator MFA enrolment restored ({len(rows)} accounts).')


def prepare():
    restore()    # left over from a run that was killed
    out = cleanup._psql(
        'select coalesce(json_agg(t), \'[]\') from (select id, mfa_secret, mfa_recovery_codes, '
        f'mfa_confirmed_at::text from users where role in {ROLES}) t;')
    with open(SAVE, 'w', encoding='utf-8') as f:
        f.write(out)
    atexit.register(restore)
    cleanup._psql('update users set mfa_secret = null, mfa_recovery_codes = null, '
                  f'mfa_confirmed_at = null where role in {ROLES};')


def code(secret, step):
    key = base64.b32decode(secret)
    digest = hmac.new(key, struct.pack('>Q', step), hashlib.sha1).digest()
    offset = digest[19] & 15
    return '%06d' % ((struct.unpack('>I', digest[offset:offset + 4])[0] & 0x7fffffff) % 1000000)


def fresh_code(email):
    while True:
        now = int(time.time()) // 30
        used = _USED.setdefault(email, set())
        for step in (now, now + 1, now - 1):
            if step not in used:
                used.add(step)
                return code(SECRETS[email], step)
        time.sleep(5)
