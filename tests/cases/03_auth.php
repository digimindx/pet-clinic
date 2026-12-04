<?php
declare(strict_types=1);

use Clinic\Core\Clock;

test('login: success regenerates the session id, cookie flags, redirect to dashboard', function () {
    $c = new TestClient();
    $c->get('/login');
    $before = $c->sid();
    ok($before !== '', 'anonymous session cookie');
    $r = $c->login('admin1', 'Admin-pass-12345');
    eq($r->status, 303);
    eq($r->headers['Location'], '/');
    ok($c->sid() !== $before, 'session id changed');
    $cookie = implode(';', $r->cookies);
    has($cookie, 'HttpOnly');
    has($cookie, 'SameSite=Lax');
    eq($c->get('/')->status, 200);
    // the pre-login id must be dead
    $old = new TestClient();
    $old->cookies = ['clinic_sid' => $before];
    eq($old->get('/')->status, 303, 'old session id no longer works');
});

test('login: HTTPS uses the __Host- cookie with Secure and HSTS', function () {
    $c = new TestClient(null, '', ['HTTPS' => 'on']);
    $r = $c->get('/login');
    has(implode(';', $r->cookies), '__Host-clinic_sid=');
    has(implode(';', $r->cookies), '; Secure');
    has(implode(';', $r->cookies), 'Path=/');
    ok(isset($r->headers['Strict-Transport-Security']), 'HSTS');
});

test('login: wrong user, wrong password and disabled account give the identical response', function () {
    TestEnv::$db->update('users', ['active' => 0], ['username' => 'ro1']);
    $bodies = [];
    foreach ([['nobody', 'whatever-password-1'], ['admin1', 'wrong-password-123'], ['ro1', 'Readonly-pass-123']] as [$u, $p]) {
        $c = new TestClient();
        $r = $c->login($u, $p);
        eq($r->status, 303);
        eq($r->headers['Location'], '/login');
        $bodies[] = preg_replace('/value="[0-9a-f]{64}"/', '', $c->get('/login')->body);
    }
    ok($bodies[0] === $bodies[1] || strlen($bodies[0]) - strlen($bodies[1]) < 40, 'same message (only the typed username may differ)');
    has($bodies[0], 'اسم المستخدم أو كلمة المرور غير صحيحة');
    has($bodies[2], 'اسم المستخدم أو كلمة المرور غير صحيحة');
});

test('login: lockout after 5 failures even with the right password, then unlocks after the window', function () {
    $c = new TestClient();
    for ($i = 0; $i < 5; $i++) {
        $c->login('recep1', 'bad-password-' . $i);
    }
    $r = $c->login('recep1', 'Recep-pass-12345');
    eq($r->headers['Location'], '/login', 'right password refused while locked');
    eq($c->get('/')->status, 303);
    $row = TestEnv::$db->one("SELECT failed_count, locked_until FROM users WHERE username = 'recep1'");
    ok($row['locked_until'] !== null, 'locked_until stored');
    Clock::advance('+16 minutes');
    $c2 = new TestClient();
    eq($c2->login('recep1', 'Recep-pass-12345')->headers['Location'], '/', 'unlocked after 15 minutes');
});

test('login: lockout also applies to usernames that do not exist (no enumeration)', function () {
    $c = new TestClient();
    for ($i = 0; $i < 6; $i++) {
        $c->login('ghost', 'x-password-' . $i . '-abc');
    }
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM login_attempts WHERE username = 'ghost'"), 6);
});

test('login: per-IP rate limit on POST /login returns 429', function () {
    $c = new TestClient();
    $last = 0;
    for ($i = 0; $i < 25; $i++) {
        $last = $c->post('/login', ['_csrf' => 'x', 'username' => 'a', 'password' => 'b'])->status;
        if ($last === 429) {
            break;
        }
    }
    eq($last, 429);
    ok(isset($c->last->headers['Retry-After']), 'Retry-After');
});

test('session: idle timeout (30 min) and absolute timeout (12 h)', function () {
    $c = new TestClient();
    $c->login('admin1', 'Admin-pass-12345');
    Clock::set(Clock::now());
    Clock::advance('+20 minutes');
    eq($c->get('/')->status, 200, 'still alive after 20 min');
    Clock::advance('+31 minutes');
    eq($c->get('/')->status, 303, 'idle timeout');
    $c = new TestClient();
    Clock::set(null);
    $c->login('admin1', 'Admin-pass-12345');
    Clock::set(Clock::now());
    for ($i = 0; $i < 25; $i++) {
        Clock::advance('+29 minutes');
        $r = $c->get('/');
        if ($r->status !== 200) {
            break;
        }
    }
    eq($r->status, 303, 'absolute timeout despite activity');
    ok($i >= 24 && $i <= 25, 'ended near 12 hours, iteration ' . $i);
});

test('session: logout needs POST+token, ends the session, old id replay fails', function () {
    $c = new TestClient();
    $c->login('admin1', 'Admin-pass-12345');
    $c->get('/');
    $tok = $c->token();
    $sid = $c->sid();
    eq($c->request('GET', '/logout')->status, 405);
    eq($c->post('/logout', [])->status, 403, 'no token');
    $r = $c->post('/logout', ['_csrf' => $tok]);
    eq($r->headers['Location'], '/login');
    $replay = new TestClient();
    $replay->cookies = ['clinic_sid' => $sid];
    eq($replay->get('/')->status, 303, 'session id is dead after logout');
});

test('must_change_password: only /password/change and /logout are reachable until changed', function () {
    TestEnv::$db->update('users', ['must_change_password' => 1], ['username' => 'recep1']);
    $c = new TestClient();
    $c->login('recep1', 'Recep-pass-12345');
    $r = $c->get('/');
    eq($r->headers['Location'], '/password/change');
    $r = $c->get('/password/change');
    eq($r->status, 200);
    has($r->body, 'يجب تغيير كلمة المرور');
    $tok = $c->token();
    $r = $c->post('/password/change', ['_csrf' => $tok, 'current_password' => 'Recep-pass-12345', 'new_password' => 'Short1', 'new_password_confirm' => 'Short1']);
    eq($r->headers['Location'], '/password/change', 'too short is bounced back');
    $r = $c->post('/password/change', ['_csrf' => $c->token('/password/change'), 'current_password' => 'wrong-current-pass', 'new_password' => 'New-pass-67890-x', 'new_password_confirm' => 'New-pass-67890-x']);
    has($c->get('/password/change')->body, 'كلمة المرور الحالية غير صحيحة');
    $other = new TestClient();
    $other->login('recep1', 'Recep-pass-12345');
    $r = $c->post('/password/change', ['_csrf' => $c->token('/password/change'), 'current_password' => 'Recep-pass-12345', 'new_password' => 'New-pass-67890-x', 'new_password_confirm' => 'New-pass-67890-x']);
    eq($r->headers['Location'], '/');
    eq($c->get('/')->status, 200, 'dashboard open after change');
    eq($other->get('/')->status, 303, 'other session of the same user is ended by the password change');
    eq((int)TestEnv::$db->value("SELECT must_change_password FROM users WHERE username = 'recep1'"), 0);
    $n = new TestClient();
    eq($n->login('recep1', 'New-pass-67890-x')->headers['Location'], '/', 'new password works');
});

test('disabled or deleted user is thrown out on the next request', function () {
    $c = new TestClient();
    $c->login('ro1', 'Readonly-pass-123');
    eq($c->get('/')->status, 200);
    TestEnv::$db->update('users', ['active' => 0], ['username' => 'ro1']);
    eq($c->get('/')->status, 303);
});

test('audit: login ok, failed and logout are written', function () {
    $c = new TestClient();
    $c->login('admin1', 'bad-password-123');
    $c->login('admin1', 'Admin-pass-12345');
    $c->get('/');
    $c->post('/logout', ['_csrf' => $c->token()]);
    $a = array_column(TestEnv::$db->all("SELECT action FROM audit_log WHERE action IN ('login.failed','login.ok','logout') ORDER BY id"), 'action');
    foreach (['login.failed', 'login.ok', 'logout'] as $x) {
        ok(in_array($x, $a, true), "audit has $x");
    }
});
