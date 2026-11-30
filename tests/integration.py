"""Run local HTTP integration checks against an isolated temporary MariaDB database.

Requires MariaDB CLI, PHP CLI/server, and a working local config.php. Never points at
or writes to the configured application database. Outbound email is disabled.
"""
import hashlib
import http.cookiejar
import os
import pathlib
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

ROOT = pathlib.Path(__file__).resolve().parents[1]
DB = 'dropshipping_test_' + uuid.uuid4().hex[:10]
ADMIN_PASSWORD = 'TestAdmin!123'
USER_PASSWORD = 'TestUser!123'
DB_SOCKET = os.environ['TEST_DB_SOCKET']
if not pathlib.Path(DB_SOCKET).is_socket():
    raise RuntimeError('Start a disposable MariaDB instance and set TEST_DB_SOCKET')
DB_USER = 'root'


def mariadb(sql, database=None):
    args = ['mariadb', '--no-defaults', '--socket', DB_SOCKET, '--batch', '--skip-column-names', '-u', DB_USER]
    if database:
        args.append(database)
    return subprocess.run(args, input=sql, text=True, capture_output=True, check=True,
                          env=dict(os.environ, MYSQL_PWD='')).stdout.strip()


def request(opener, base, path, data=None, headers=None, method=None):
    payload = None if data is None else (data if isinstance(data, bytes) else urllib.parse.urlencode(data).encode())
    req = urllib.request.Request(base + path, data=payload, headers=headers or {}, method=method)
    try:
        with opener.open(req, timeout=15) as response:
            return response.status, response.read().decode(), response.headers
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode(), error.headers


def csrf(html):
    match = re.search(r'<meta name="csrf-token" content="([a-f0-9]+)"', html)
    if not match:
        match = re.search(r'name="csrf_token" value="([a-f0-9]+)"', html)
    assert match, 'CSRF token missing'
    return match.group(1)


def check(condition, label):
    assert condition, label
    print('PASS', label)


with tempfile.TemporaryDirectory(prefix='dropshipping-integration-') as tmp:
    app = pathlib.Path(tmp) / 'app'
    shutil.copytree(ROOT, app, ignore=shutil.ignore_patterns('.git', 'cache', '__pycache__'))
    shutil.copyfile(ROOT / 'config.example.php', app / 'config.php')
    dump = pathlib.Path(os.environ['TEST_SCHEMA_SQL']).read_text()

    lines = []
    skipping = False
    for line in dump.splitlines(True):
        if line.startswith('INSERT INTO '):
            skipping = True
        if not skipping:
            lines.append(line)
        if skipping and line.rstrip().endswith(';'):
            skipping = False

    server = None
    try:
        mariadb(f'CREATE DATABASE `{DB}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;')
        mariadb(''.join(lines), DB)
        mariadb((ROOT / 'database/migrations/2026-11-10-verification-expiry.sql').read_text(), DB)
        mariadb((ROOT / 'database/migrations/2026-11-10-newsletter.sql').read_text(), DB)
        mariadb("INSERT INTO tools (name, slug, price_type, price_from, is_active) VALUES ('Test Tool', 'test-tool', 'paid', 10.00, 1);", DB)
        tool_id = int(mariadb('SELECT id FROM tools WHERE slug="test-tool";', DB))
        admin_hash = subprocess.check_output(['php', '-r', f'echo password_hash("{ADMIN_PASSWORD}", PASSWORD_DEFAULT);'], text=True)
        mariadb(f"INSERT INTO admins (username, password) VALUES ('testadmin', '{admin_hash}');", DB)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}'
        env = dict(os.environ, APP_DISABLE_OUTBOUND_EMAIL='1', APP_RATE_NAMESPACE=DB,
                   APP_RATE_DIR=str(pathlib.Path(tmp)/'rates'), APP_CACHE_DIR=str(pathlib.Path(tmp)/'cache'),
                   APP_HTTPS_ONLY='0', DB_SOCKET=DB_SOCKET, DB_NAME=DB, DB_USER=DB_USER,
                   DB_PASSWORD='', GROQ_API_KEY='')
        server = subprocess.Popen(['php', '-d', f'session.save_path={tmp}', '-S', f'127.0.0.1:{port}', '-t', str(app)],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=env)
        for _ in range(50):
            try:
                urllib.request.urlopen(base + '/register.php', timeout=1).close()
                break
            except Exception:
                time.sleep(.1)
        else:
            raise RuntimeError('PHP server failed to start')

        user_cookies = http.cookiejar.CookieJar()
        user = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(user_cookies))
        admin = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, html, headers = request(user, base, '/register.php')
        check('httponly' in headers.get('Set-Cookie', '').lower() and 'samesite=lax' in headers.get('Set-Cookie', '').lower(), 'session cookie has HttpOnly and SameSite')
        token = csrf(html)
        signup = dict(username='testuser', email='test@example.test', password=USER_PASSWORD, agree_terms='1')
        status, html, _ = request(user, base, '/register.php', dict(signup, csrf_token='wrong'))
        check('Security check failed' in html, 'registration rejects bad CSRF')
        status, html, _ = request(user, base, '/register.php', dict(signup, csrf_token=token))
        row = mariadb("SELECT CONCAT(is_verified, ',', email_verified, ',', verification_token) FROM users WHERE email='test@example.test';", DB)
        check(row.startswith('0,0,') and len(row.split(',')[2]) == 64, 'registration requires email verification')
        verify_token = row.split(',')[2]
        status, html, _ = request(user, base, '/login.php')
        login_token = csrf(html)
        status, html, _ = request(user, base, '/login.php', dict(email=signup['email'], password=USER_PASSWORD, csrf_token=login_token))
        check('verify your email' in html, 'unverified login blocked')
        mariadb("UPDATE users SET verification_token_expires=DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE email='test@example.test';", DB)
        status, html, _ = request(user, base, '/verify-email.php?token=' + verify_token)
        check('Verification Failed' in html, 'expired verification link is rejected')
        status, html, _ = request(user, base, '/resend-verification.php')
        status, html, _ = request(user, base, '/resend-verification.php', dict(email=signup['email'], csrf_token=csrf(html)))
        verify_token = mariadb("SELECT verification_token FROM users WHERE email='test@example.test';", DB)
        check(len(verify_token) == 64, 'verification resend rotates expired token')
        status, html, _ = request(user, base, '/verify-email.php?token=' + verify_token)
        check('Email verified' in html and mariadb("SELECT CONCAT(is_verified, email_verified) FROM users WHERE email='test@example.test';", DB) == '11', 'verification sets both flags')
        status, html, _ = request(user, base, '/login.php', dict(email=signup['email'], password=USER_PASSWORD, csrf_token='wrong'))
        check('Security check failed' in html, 'login rejects bad CSRF')
        status, html, _ = request(user, base, '/login.php')
        anonymous_session = next(iter(user_cookies)).value
        status, html, _ = request(user, base, '/login.php', dict(email=signup['email'], password=USER_PASSWORD, csrf_token=csrf(html)))
        check('My Dashboard' in html or 'Welcome back' in html, 'verified login works')
        check(next(iter(user_cookies)).value != anonymous_session, 'login rotates session ID')
        token = csrf(html)

        guest = urllib.request.build_opener()
        for route in ('/bookmarks.php', '/api/stack-action.php', '/save-stack.php', '/save-roadmap.php'):
            status, body, _ = request(guest, base, route, b'{}', {'Content-Type': 'application/json'})
            check(status == 401, route + ' rejects anonymous requests')

        status, admin_html, _ = request(user, base, '/admin/index.php')
        check(status == 200 and 'Log In to Dashboard' in admin_html, 'regular account cannot enter administrator dashboard')

        status, form, _ = request(user, base, '/submit.php')
        basic_submission = {'tool_name': 'Fixture Tool', 'description': 'Example', 'contact_email': 'submit@example.test',
                            'plan': 'free', 'csrf_token': csrf(form)}
        status, html, _ = request(user, base, '/submit.php', dict(basic_submission, website_url='ftp://example.test/tool'))
        check('HTTPS website URL' in html and mariadb('SELECT COUNT(*) FROM submissions;', DB) == '0',
              'public submissions reject non-web URL schemes')
        status, html, _ = request(user, base, '/submit.php', dict(basic_submission, website_url='https://example.test/tool'))
        check('submission has been received' in html and mariadb('SELECT COUNT(*) FROM submissions;', DB) == '1',
              'public submissions retain valid HTTPS links')

        status, body, _ = request(user, base, '/api/newsletter.php', dict(email='news@example.test', csrf_token='bad'))
        check(status == 403, 'newsletter rejects bad CSRF')
        status, body, _ = request(user, base, '/api/newsletter.php', dict(email='news@example.test', csrf_token=token))
        check(status == 200 and 'subscribed' in body and mariadb("SELECT COUNT(*) FROM newsletter_subscribers WHERE email='news@example.test';", DB) == '1', 'newsletter persists subscription')
        mariadb('DROP TABLE newsletter_subscribers;', DB)
        status, body, _ = request(user, base, '/api/newsletter.php', dict(email='other@example.test', csrf_token=token))
        check(status == 503 and 'unavailable' in body, 'newsletter reports storage failure')
        mariadb((ROOT / 'database/migrations/2026-11-10-newsletter.sql').read_text(), DB)

        import json
        def jsonpost(client, path, value, csrf_token=None, origin=None):
            headers = {'Content-Type': 'application/json'}
            if csrf_token is not None:
                headers['X-CSRF-Token'] = csrf_token
            if origin:
                headers['Origin'] = origin
            return request(client, base, path, json.dumps(value).encode(), headers)

        for path, value in [('/bookmarks.php', {'action': 'toggle', 'tool_id': tool_id}),
                            ('/upvote.php', {'tool_id': tool_id}),
                            ('/api/stack-action.php', {'action': 'add', 'tool_id': tool_id}),
                            ('/save-stack.php', {'experience': 'beginner', 'budget': 'free'}),
                            ('/save-roadmap.php', {'beginner': [True]})]:
            status, body, _ = jsonpost(user, path, value)
            check(status == 403, path + ' rejects missing CSRF')
        status, body, _ = jsonpost(user, '/save-stack.php', {'experience': 'beginner', 'budget': 'free'}, token)
        check(status == 200 and mariadb('SELECT COUNT(*) FROM user_stack;', DB) == '1', 'stack save works with CSRF')
        status, body, _ = jsonpost(user, '/save-roadmap.php', {'beginner': [True]}, token)
        check(status == 200 and mariadb('SELECT COUNT(*) FROM user_roadmap;', DB) == '1', 'roadmap save works with CSRF')
        status, body, _ = jsonpost(user, '/save-stack.php', {'experience': [], 'budget': 'free'}, token)
        check(status == 400, 'stack rejects malformed choices')
        status, body, _ = jsonpost(user, '/save-roadmap.php', {'beginner': 'true'}, token)
        check(status == 400, 'roadmap rejects non-array steps')
        original_id = int(mariadb("SELECT id FROM users WHERE username='testuser';", DB))
        mariadb(f"INSERT INTO users (username,email,password,is_verified,email_verified) VALUES ('testsecond','second@example.test','{admin_hash}',1,1);", DB)
        alternate_id = int(mariadb("SELECT id FROM users WHERE username='testsecond';", DB))
        alternate = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, form, _ = request(alternate, base, '/login.php')
        status, dashboard, _ = request(alternate, base, '/login.php',
            dict(email='second@example.test', password=ADMIN_PASSWORD, csrf_token=csrf(form)))
        second_token = csrf(dashboard)
        status, body, _ = jsonpost(alternate, '/save-stack.php',
                                  {'experience': 'advanced', 'budget': 'high', 'user_id': original_id}, second_token)
        records = mariadb('SELECT user_id, JSON_UNQUOTE(JSON_EXTRACT(tools_json, "$.experience")) FROM user_stack ORDER BY user_id;', DB)
        check(status == 200 and records.splitlines() == [f'{original_id}\tbeginner', f'{alternate_id}\tadvanced'],
              'another customer cannot change the first customer stack using a submitted user ID')
        browser_check = os.environ.get('APP_BROWSER_CHECK')
        if browser_check:
            subprocess.run(['/tmp/ds-browser-venv/bin/python', browser_check, base], check=True,
                           env=dict(os.environ, FIXTURE_USER_EMAIL=signup['email'], FIXTURE_USER_PASSWORD=USER_PASSWORD,
                                    FIXTURE_ADMIN_NAME='testadmin', FIXTURE_ADMIN_PASSWORD=ADMIN_PASSWORD))



        status, body, _ = jsonpost(user, '/price-alerts.php', {'tool_id': tool_id, 'enable': True})
        check(status == 403, 'price alert rejects bad CSRF')
        status, body, _ = jsonpost(user, '/price-alerts.php', {'tool_id': tool_id, 'enable': True, 'csrf_token': token})
        check(status == 200 and 'true' in body and mariadb('SELECT is_active FROM price_alerts LIMIT 1;', DB) == '1', 'price alert enables through PDO')
        subprocess.run(['php', str(app / 'check-price-changes.php')], check=True, capture_output=True, env=env)
        check(mariadb('SELECT last_price FROM price_history LIMIT 1;', DB) == '10.00', 'price checker records initial price')
        status, body, _ = jsonpost(user, '/price-alerts.php', {'tool_id': tool_id, 'enable': False, 'csrf_token': token})
        mariadb('UPDATE tools SET price_from=12.00 WHERE slug="test-tool";', DB)
        subprocess.run(['php', str(app / 'check-price-changes.php')], check=True, capture_output=True, env=env)
        check(mariadb('SELECT last_price FROM price_history LIMIT 1;', DB) == '12.00', 'price checker tracks changes with no active subscriber')

        status, body, _ = request(user, base, '/api/chat-api.php', method='GET')
        check(status == 405, 'chat rejects GET')
        status, body, headers = jsonpost(user, '/api/chat-api.php', {'message': 'hi'}, origin='https://evil.example')
        check(status == 403 and not headers.get('Access-Control-Allow-Origin'), 'chat rejects cross-origin request without CSRF or CORS')
        status, body, _ = jsonpost(user, '/api/chat-api.php', {'message': 'hi'}, token)
        check(status == 200 and 'reply' in body, 'chat responds to authenticated request')
        for _ in range(19):
            status, body, _ = jsonpost(user, '/api/chat-api.php', {'message': 'hi'}, token)
        status, body, _ = jsonpost(user, '/api/chat-api.php', {'message': 'hi'}, token)
        check(status == 429, 'chat enforces per-user rate limit')

        status, html, _ = request(user, base, '/tool/index.php?slug=test-tool')
        review_token = csrf(html)
        status, html, _ = request(user, base, '/tool/index.php?slug=test-tool', dict(submit_review='1', rating='4', comment='A useful test tool for our store.', csrf_token=review_token))
        check('pending moderation' in html and mariadb('SELECT CONCAT(approved, ",", review_count) FROM reviews JOIN tools ON tools.id=reviews.tool_id LIMIT 1;', DB) == '0,0', 'review starts pending without affecting rating')
        status, html, _ = request(admin, base, '/admin/login.php')
        status, html, _ = request(admin, base, '/admin/login.php', dict(username='testadmin', password=ADMIN_PASSWORD, csrf_token=csrf(html)))
        status, html, _ = request(admin, base, '/admin/reviews/index.php')
        admin_token = csrf(html)
        status, html, _ = request(admin, base, '/admin/reviews/index.php', dict(id='1', action='approve', csrf_token='wrong'))
        check(status == 403 and mariadb('SELECT approved FROM reviews WHERE id=1;', DB) == '0', 'review approval rejects bad CSRF')
        status, html, _ = request(admin, base, '/admin/reviews/index.php', dict(id='1', action='approve', csrf_token=admin_token))
        check(mariadb('SELECT CONCAT(review_count, ",", rating) FROM tools WHERE slug="test-tool";', DB) == '1,4.00', 'approval updates rating')
        status, html, _ = request(admin, base, '/admin/reviews/index.php', dict(id='1', action='delete', csrf_token='wrong'))
        check(status == 403 and mariadb('SELECT COUNT(*) FROM reviews;', DB) == '1', 'review deletion rejects bad CSRF')
        status, html, _ = request(admin, base, '/admin/reviews/index.php', dict(id='1', action='delete', csrf_token=admin_token))
        check(mariadb('SELECT CONCAT(review_count, ",", rating) FROM tools WHERE slug="test-tool";', DB) == '0,0.00', 'deletion recalculates rating')

        status, html, _ = request(user, base, '/forgot-password.php')
        status, html, _ = request(user, base, '/forgot-password.php', dict(email=signup['email'], csrf_token=csrf(html)))
        stored_reset = mariadb("SELECT reset_token FROM users WHERE email='test@example.test';", DB)
        check(len(stored_reset) == 64, 'password reset creates token digest')
        status, _, _ = request(user, base, '/reset-password.php?token=' + stored_reset)
        check(status == 400, 'stored reset digest cannot be used as the reset link')
        reset_token = secrets.token_hex(32)
        reset_digest = hashlib.sha256(reset_token.encode()).hexdigest()
        mariadb(f"UPDATE users SET reset_token='{reset_digest}' WHERE email='test@example.test';", DB)
        status, html, _ = request(user, base, '/reset-password.php?token=' + reset_token)
        reset_csrf = csrf(html)
        status, html, _ = request(user, base, '/reset-password.php?token=' + reset_token, dict(token=reset_token, password='NewPassword!123', confirm='NewPassword!123', csrf_token='bad'))
        check('Security check failed' in html, 'password reset rejects bad CSRF')
        status, html, _ = request(user, base, '/reset-password.php?token=' + reset_token, dict(token=reset_token, password='weakpass', confirm='weakpass', csrf_token=reset_csrf))
        check('uppercase letter' in html, 'password reset enforces password policy')
        status, html, _ = request(user, base, '/reset-password.php?token=' + reset_token, dict(token=reset_token, password='NewPassword!123', confirm='NewPassword!123', csrf_token=reset_csrf))
        check(mariadb("SELECT reset_token IS NULL FROM users WHERE email='test@example.test';", DB) == '1', 'password reset consumes token')
        status, _, _ = request(user, base, '/reset-password.php?token=' + reset_token)
        check(status == 400, 'password reset rejects token replay')
        status, html, _ = request(user, base, '/profile.php')
        check('Sign In' in html or 'Welcome Back' in html, 'password reset revokes existing session')
        status, html, _ = request(user, base, '/login.php')
        status, html, _ = request(user, base, '/login.php', dict(email=signup['email'], password='NewPassword!123', csrf_token=csrf(html)))
        status, html, _ = request(user, base, '/profile.php')
        profile_csrf = csrf(html)
        status, html, _ = request(user, base, '/profile.php', dict(update_profile='1', username='testuser', email='changed@example.test', current_password='wrong', csrf_token=profile_csrf))
        check('current password' in html and mariadb('SELECT email FROM users WHERE username="testuser";', DB) == signup['email'], 'email change requires current password')
        status, html, _ = request(user, base, '/profile.php', dict(update_profile='1', username='testuser', email='changed@example.test', current_password='NewPassword!123', csrf_token=profile_csrf))
        check('could not send' in html and mariadb('SELECT email FROM users WHERE username="testuser";', DB) == signup['email'], 'failed email delivery keeps current address')
        server.terminate()
        server.wait(timeout=5)
        env['APP_TEST_MAIL_SINK'] = '1'
        server = subprocess.Popen(['php', '-d', f'session.save_path={tmp}', '-S', f'127.0.0.1:{port}', '-t', str(app)],
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=env)
        for _ in range(50):
            try:
                urllib.request.urlopen(base + '/register.php', timeout=1).close()
                break
            except Exception:
                time.sleep(.1)
        status, html, _ = request(user, base, '/profile.php')
        profile_csrf = csrf(html)
        status, html, _ = request(user, base, '/profile.php', dict(update_profile='1', username='testuser', email='changed@example.test', current_password='NewPassword!123', csrf_token=profile_csrf))
        check(mariadb('SELECT CONCAT(is_verified, email_verified) FROM users WHERE username="testuser";', DB) == '00', 'email change requires reverification')
        new_verify = mariadb('SELECT verification_token FROM users WHERE username="testuser";', DB)
        status, html, _ = request(user, base, '/profile.php')
        check('Sign In' in html or 'Welcome Back' in html, 'email change ends current session')
        request(user, base, '/verify-email.php?token=' + new_verify)
        status, html, _ = request(user, base, '/login.php')
        status, html, _ = request(user, base, '/login.php', dict(email='changed@example.test', password='NewPassword!123', csrf_token=csrf(html)))
        status, html, _ = request(user, base, '/profile.php')
        profile_csrf = csrf(html)
        status, body, _ = request(user, base, '/profile.php', dict(delete_account='1', current_password='wrong', csrf_token=profile_csrf))
        check(status == 403 and mariadb('SELECT COUNT(*) FROM users WHERE username="testuser";', DB) == '1', 'account deletion requires password')
        status, body, _ = request(user, base, '/profile.php', dict(delete_account='1', current_password='NewPassword!123', csrf_token=profile_csrf))
        check(mariadb('SELECT COUNT(*) FROM users WHERE username="testuser";', DB) == '0', 'account deletion removes user')
    finally:
        if server:
            server.terminate()
            server.wait(timeout=5)
        mariadb(f'DROP DATABASE IF EXISTS `{DB}`;')
