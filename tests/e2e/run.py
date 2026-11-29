"""End-to-end and security tests over real HTTP against the disposable site from tests/local/setup.sh.

Covers: login-based admin screens (entry list, entry detail, print, forms list), the Gravity Forms
REST API with an application password, unauthenticated access, CSRF on Yaso's own screens,
planted secrets never appearing in any response or in the logs, PHP notices, and a clean
deactivate/uninstall. Exit code 1 on any failure. Never run against a real site.
SPDX-License-Identifier: GPL-2.0-or-later
"""
import json
import os
import re
import subprocess
import sys

import requests

STATE = json.load(open(os.environ.get('YASO_STATE', '/tmp/yaso-test/state.json')))
SITE, URL = STATE['site'], STATE['url']
HERE = os.path.dirname(os.path.abspath(__file__))
PLANTED = ['PLANTEDdbPASS9988776655', 'PLANTEDauthKEY-', 'PLANTEDnonceSALT-', 'PLANTEDoptKEY112233445566']
for k in ('HTTPS_PROXY', 'HTTP_PROXY', 'https_proxy', 'http_proxy'):
    os.environ.pop(k, None)

results = []
bodies = []


def check(name, ok, detail=''):
    results.append((name, bool(ok), detail))
    print(('PASS ' if ok else 'FAIL ') + name + ('' if ok else '  -> ' + str(detail)[:300]))


def php(*args):
    return subprocess.run(['php', *args], capture_output=True, text=True, check=True).stdout


def session(login, password):
    s = requests.Session()
    s.get(URL + '/wp-login.php', timeout=30)
    r = s.post(URL + '/wp-login.php', data={'log': login, 'pwd': password, 'wp-submit': 'Log In', 'testcookie': '1', 'redirect_to': URL + '/wp-admin/'}, timeout=30, allow_redirects=True)
    bodies.append(r.text)
    return s


def get(s, path, **kw):
    r = s.get(URL + path, timeout=60, allow_redirects=False, **kw)
    bodies.append(r.text)
    return r


if not STATE.get('gf'):
    print('Gravity Forms not installed on the test site: end-to-end tests need it.')
    sys.exit(1)

subprocess.run(['bash', os.path.join(HERE, '..', 'local', 'sync.sh')], check=True, capture_output=True)
seed = json.loads(php(os.path.join(HERE, 'seed.php'), SITE))
A, B = int(seed['forms']['a']), int(seed['forms']['b'])
E = seed['entries']
APP = ('staff1', seed['app_password'])

# --- Admin screens as a restricted user -------------------------------------------------------
staff = session('staff1', 'Staff1-Local-Only-xyz')
r = get(staff, f'/wp-admin/admin.php?page=gf_entries&id={A}')
check('entry list loads for allowed form', r.status_code == 200, r.status_code)
check('entry list shows boys entries', '>Ali<' in r.text and '>Omar<' in r.text, 'missing names')
check('entry list hides girls entries', not any(f'>{n}<' in r.text for n in ('Sara', 'Mona', 'Huda')), 'hidden names leaked')

r = get(staff, f'/wp-admin/admin.php?page=gf_entries&view=entry&id={A}&lid={E["Ali"]}')
check('allowed entry detail opens', r.status_code == 200 and 'Ali' in r.text, r.status_code)
r = get(staff, f'/wp-admin/admin.php?page=gf_entries&view=entry&id={A}&lid={E["Sara"]}')
check('hidden entry detail refused (403)', r.status_code == 403 and 'Sara' not in r.text, r.status_code)
r = get(staff, f'/wp-admin/admin.php?page=gf_entries&view=entry&id={A}&lid={E["Good"]}')
check('entry of another form refused (403)', r.status_code == 403, r.status_code)
r = get(staff, f'/wp-admin/admin.php?page=gf_entries&view=entry&id={A}&pos=3')
check('entry by position never reaches hidden entries', not any(n in r.text for n in ('sara@example', 'mona@example', 'huda@example')), 'hidden entry shown by position')

r = get(staff, f'/?gf_page=print-entry&fid={A}&lid={E["Ali"]},{E["Sara"]}')
check('print with a hidden entry refused', r.status_code == 403 and 'Sara' not in r.text, r.status_code)
r = get(staff, f'/?gf_page=print-entry&fid={A}&lid=0')
check('bulk print (all) excludes hidden entries', 'Sara' not in r.text and 'Ali' in r.text, r.status_code)

r = get(staff, f'/wp-admin/admin.php?page=gf_entries&id={B}')
check('entries of a denied form not shown', r.status_code != 200 or 'Good' not in r.text, r.status_code)
r = get(staff, '/wp-admin/admin.php?page=gf_edit_forms')
check('forms list hides the denied form', 'aria-label="Feedback (Edit)"' not in r.text and 'aria-label="Registrations (Edit)"' in r.text, 'list content')
r = staff.post(URL + f'/wp-admin/admin.php?page=gf_entries&id={A}', data={'action': 'delete', 'entry[]': [str(E['Sara'])]}, timeout=60, allow_redirects=False)
bodies.append(r.text)
check('bulk action naming a hidden entry refused', r.status_code == 403, r.status_code)
exists = php('-r', f'$_SERVER["HTTP_HOST"]="127.0.0.1:8980";require "{SITE}/wp-load.php";echo is_wp_error(GFAPI::get_entry({E["Sara"]}))?"gone":"kept";')
check('hidden entry still exists after refused bulk delete', exists.strip() == 'kept', exists)

r = get(staff, f'/wp-admin/admin.php?page=yaso-permissions')
check('restricted user cannot open Yaso settings', r.status_code in (403, 500) or 'Sorry' in r.text, r.status_code)
r = staff.post(URL + '/wp-admin/admin-post.php', data={'action': 'yaso_permissions', 'op': 'settings', 'enabled': ''}, timeout=60, allow_redirects=False)
bodies.append(r.text)
check('restricted user cannot change settings (admin-post)', r.status_code == 403, r.status_code)

# --- CSRF on Yaso's own screen, as an administrator -----------------------------------------
admin = session('admin', 'Adm1n-Local-Only-xyz')
r = admin.post(URL + '/wp-admin/admin-post.php', data={'action': 'yaso_permissions', 'op': 'settings', 'enabled': ''}, timeout=60, allow_redirects=False)
bodies.append(r.text)
check('settings change without nonce refused', r.status_code == 403, r.status_code)
enabled = php('-r', f'$_SERVER["HTTP_HOST"]="127.0.0.1:8980";require "{SITE}/wp-load.php";echo (int) Yaso\\Permissions\\Settings::get("enabled");')
check('enforcement still on after CSRF attempt', enabled.strip() == '1', enabled)
for tab in ('settings', 'defaults', 'import', 'check', 'log'):
    r = get(admin, f'/wp-admin/admin.php?page=yaso-permissions&tab={tab}')
    check(f'admin tab "{tab}" renders', r.status_code == 200 and 'yaso-wrap' in r.text, r.status_code)
r = get(admin, f'/wp-admin/admin.php?page=gf_edit_forms&view=settings&subview=yaso_permissions&id={A}')
check('form Permissions tab renders with editor', r.status_code == 200 and 'yaso-editor' in r.text, r.status_code)
m = re.search(r'name="_wpnonce" value="([a-f0-9]+)"', r.text)
rules = {'form': [{'name': 'E2E', 'target_type': 'role', 'operator': 'is', 'targets': ['volunteer'], 'caps': {'gravityforms_export_entries': 'deny'}}],
         'entry': [{'name': '', 'target_type': 'role', 'operator': 'is', 'targets': ['staff_team'], 'effect': 'can', 'view': 'match_all', 'logic': [{'field': '2', 'operator': 'is', 'value': 'boys'}]}]}
r2 = admin.post(URL + '/wp-admin/admin-post.php', data={'action': 'yaso_permissions_form', 'form_id': str(A), '_wpnonce': m.group(1) if m else '', 'yaso_rules': json.dumps(rules)}, timeout=60, allow_redirects=False)
saved = php('-r', f'$_SERVER["HTTP_HOST"]="127.0.0.1:8980";require "{SITE}/wp-load.php";echo json_encode(Yaso\\Permissions\\Plugin::rules()->get({A},"form"));')
check('rules saved through the real form (nonce from the page)', r2.status_code == 302 and '"E2E"' in saved, (r2.status_code, saved[:200]))
bad = dict(rules)
bad['form'] = [{'name': 'x', 'target_type': 'role', 'targets': ['ghost'], 'caps': {}}]
r2 = admin.post(URL + '/wp-admin/admin-post.php', data={'action': 'yaso_permissions_form', 'form_id': str(A), '_wpnonce': m.group(1) if m else '', 'yaso_rules': json.dumps(bad)}, timeout=60, allow_redirects=False)
saved = php('-r', f'$_SERVER["HTTP_HOST"]="127.0.0.1:8980";require "{SITE}/wp-load.php";echo json_encode(Yaso\\Permissions\\Plugin::rules()->get({A},"form"));')
check('invalid rules rejected, previous rules kept', '"E2E"' in saved and 'ghost' not in saved, saved[:200])
r = get(admin, f'/wp-admin/admin-ajax.php?action=yaso_permissions_user_search&q=staff')
check('user search without nonce refused', r.status_code == 403, r.status_code)

# --- REST API (gf/v2) with an application password ------------------------------------------
r = requests.get(URL + f'/wp-json/gf/v2/forms/{A}/entries', timeout=60)
bodies.append(r.text)
check('REST without authentication refused', r.status_code in (401, 403), r.status_code)
r = requests.get(URL + f'/wp-json/gf/v2/forms/{A}/entries', auth=APP, timeout=60)
bodies.append(r.text)
names = [e.get('1') for e in r.json().get('entries', [])] if r.ok else []
check('REST entry list narrowed', r.ok and set(names) == {'Ali', 'Omar', 'Khalid'}, (r.status_code, names))
check('REST total_count matches visible entries', r.ok and r.json().get('total_count') == 3, r.text[:200])
r = requests.get(URL + f'/wp-json/gf/v2/entries/{E["Sara"]}', auth=APP, timeout=60)
bodies.append(r.text)
check('REST hidden entry refused', r.status_code in (401, 403) and 'Sara' not in r.text, r.status_code)
r = requests.get(URL + f'/wp-json/gf/v2/entries/{E["Ali"]}', auth=APP, timeout=60)
bodies.append(r.text)
check('REST allowed entry readable', r.ok and r.json().get('1') == 'Ali', r.status_code)
r = requests.get(URL + f'/wp-json/gf/v2/forms/{A}/entries', params={'include': f'{E["Sara"]},{E["Good"]}'}, auth=APP, timeout=60)
bodies.append(r.text)
check('REST include= cannot pull hidden or foreign entries', 'Sara' not in r.text and 'Good' not in r.text, r.text[:200])
r = requests.get(URL + f'/wp-json/gf/v2/forms/{B}/entries', auth=APP, timeout=60)
bodies.append(r.text)
check('REST entries of a denied form refused', r.status_code in (401, 403), r.status_code)
r = requests.get(URL + '/wp-json/gf/v2/entries', auth=APP, timeout=60)
bodies.append(r.text)
check('REST all-forms entry list hides restricted and denied forms', 'Sara' not in r.text and 'Good' not in r.text, r.text[:200])
r = requests.get(URL + '/wp-json/gf/v2/forms', auth=APP, timeout=60)
bodies.append(r.text)
check('REST forms list hides the denied form', r.ok and str(B) not in r.json() and 'Feedback' not in r.text, r.text[:200])
r = requests.put(URL + f'/wp-json/gf/v2/entries/{E["Sara"]}', auth=APP, json={'1': 'Hacked', 'form_id': A}, timeout=60)
bodies.append(r.text)
check('REST update of hidden entry refused', r.status_code in (401, 403), r.status_code)
r = requests.delete(URL + f'/wp-json/gf/v2/entries/{E["Good"]}', auth=APP, timeout=60)
bodies.append(r.text)
check('REST delete on denied form refused', r.status_code in (401, 403), r.status_code)

# --- Leaks and errors -----------------------------------------------------------------------
audit = php('-r', f'$_SERVER["HTTP_HOST"]="127.0.0.1:8980";require "{SITE}/wp-load.php";global $wpdb;echo json_encode($wpdb->get_results("SELECT * FROM {{$wpdb->prefix}}yaso_audit"));')
haystack = '\n'.join(bodies) + audit
leaks = [p for p in PLANTED if p in haystack]
check('no planted secret in any response or the audit log', not leaks, leaks)
check('responses contain no server paths', SITE not in '\n'.join(bodies), 'server path leaked')
log_path = os.path.join(SITE, 'wp-content', 'debug.log')
log = open(log_path).read() if os.path.exists(log_path) else ''
ours = [l for l in log.splitlines() if 'yaso-permissions' in l]
check('no PHP notices, warnings or errors from the plugin (WP_DEBUG on)', not ours, ours[:5])

# --- Deactivate and uninstall leave nothing behind ------------------------------------------
out = php(os.path.join(HERE, 'uninstall-check.php'), SITE)
check('deactivate + uninstall leave no tables, options, capability or schedule', out.strip() == 'clean', out)

failed = [r for r in results if not r[1]]
print(f'\n{len(results) - len(failed)} passed, {len(failed)} failed')
sys.exit(1 if failed else 0)
