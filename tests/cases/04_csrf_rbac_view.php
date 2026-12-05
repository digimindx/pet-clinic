<?php
declare(strict_types=1);

use Clinic\Core\Db;
use Clinic\Core\Validator;

test('csrf: missing, wrong, other-session token and cross-origin all rejected, valid one accepted', function () {
    $c = new TestClient();
    $t = $c->token('/login');
    $post = ['username' => 'admin1', 'password' => 'Admin-pass-12345'];
    $r = $c->post('/login', $post);
    eq($r->status, 403, 'missing');
    has($r->body, 'انتهت صلاحية الصفحة');
    eq($c->post('/login', $post + ['_csrf' => str_repeat('a', 64)])->status, 403, 'wrong');
    $other = new TestClient();
    $otherTok = $other->token('/login');
    eq($c->post('/login', $post + ['_csrf' => $otherTok])->status, 403, 'token from another session');
    eq($c->post('/login', $post + ['_csrf' => $t], ['Origin' => 'http://evil.example'])->status, 403, 'cross-origin');
    eq($c->post('/login', $post + ['_csrf' => $t], ['Sec-Fetch-Site' => 'cross-site'])->status, 403, 'sec-fetch-site');
    eq($c->post('/login', $post + ['_csrf' => $t], ['Origin' => 'http://clinic.test'])->status, 303, 'same-origin ok');
    $c2 = new TestClient();
    $t2 = $c2->token('/login');
    $c2->login('admin1', 'Admin-pass-12345');
    eq($c2->post('/logout', ['_csrf' => $t2])->status, 403, 'pre-login token is dead after login (rotated)');
});

test('rbac: can() follows the seeded roles; default deny for unknown codes', function () {
    $cid = (int)TestEnv::$db->value("SELECT id FROM clinics WHERE slug = 'main'");
    $uid = fn(string $u) => (int)TestEnv::$db->value('SELECT id FROM users WHERE username = ?', [$u]);
    $admin = new Clinic\Core\Gate(TestEnv::$db, $cid, $uid('admin1'));
    $rec = new Clinic\Core\Gate(TestEnv::$db, $cid, $uid('recep1'));
    $ro = new Clinic\Core\Gate(TestEnv::$db, $cid, $uid('ro1'));
    ok($admin->can('invoice.void') && $admin->can('user.manage'), 'admin');
    ok($rec->can('owner.write') && !$rec->can('invoice.create') && !$rec->can('visit.read_clinical'), 'receptionist');
    ok($ro->can('patient.read') && !$ro->can('patient.write'), 'readonly');
    ok(!$admin->can('does.not.exist') && !$admin->can(), 'unknown/empty is denied');
    ok($rec->can('invoice.create', 'owner.read'), 'any-of');
    eq($rec->roles(), ['receptionist']);
    $other = new Clinic\Core\Gate(TestEnv::$db, $cid + 999, $uid('admin1'));
    ok(!$other->can('owner.read'), 'permissions do not cross clinics');
});

test('rbac: templates show nav entries by permission (same can() as the routes)', function () {
    $a = new TestClient();
    $a->login('admin1', 'Admin-pass-12345');
    $adm = $a->get('/')->body;
    has($adm, 'الإعدادات');
    has($adm, 'التقارير');
    $r = new TestClient();
    $r->login('recep1', 'Recep-pass-12345');
    $rec = $r->get('/')->body;
    has($rec, 'المواعيد');
    lacks($rec, 'الإعدادات');
    lacks($rec, 'التقارير');
});

test('escaping: stored Arabic with HTML metacharacters is escaped, Arabic preserved', function () {
    $evil = 'د. <script>alert(1)</script> "x" & \'y\' <img src=x onerror=alert(2)>';
    TestEnv::$db->update('users', ['display_name' => $evil], ['username' => 'admin1']);
    TestEnv::$db->update('clinics', ['name' => 'عيادة <b>الأمل</b>'], ['slug' => 'main']);
    $c = new TestClient();
    $login = $c->get('/login')->body;
    has($login, 'عيادة &lt;b&gt;الأمل&lt;/b&gt;');
    lacks($login, '<b>الأمل</b>');
    $c->login('admin1', 'Admin-pass-12345');
    $body = $c->get('/')->body;
    lacks($body, '<script>alert(1)</script>');
    lacks($body, '<img src=x');
    has($body, 'د. &lt;script&gt;alert(1)&lt;/script&gt; &quot;x&quot; &amp; &apos;y&apos; &lt;img src=x onerror=alert(2)&gt;');
    has($body, 'عيادة &lt;b&gt;الأمل&lt;/b&gt;');
    ok(preg_match('//u', $body) === 1, 'response is valid UTF-8');
    TestEnv::$db->update('clinics', ['name' => 'عيادة الأمل'], ['slug' => 'main']);
});

test('escaping: every <?= in templates goes through e()', function () {
    $bad = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(TestEnv::$root . '/templates'));
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
            foreach (file($f->getPathname()) as $n => $line) {
                if (preg_match_all('/<\?=\s*+(?!e\()/', $line)) {
                    $bad[] = basename($f->getPathname()) . ':' . ($n + 1);
                }
                // External assets are fine; inline code, inline style and inline handlers are not.
                if (preg_match('/<\?php\s+echo|\bprint\b|\bstyle="|\bon[a-z]+="/i', $line)
                    || (preg_match('/<script/i', $line) && !preg_match('/<script\s[^>]*src="[^"]+"[^>]*>\s*<\/script>/i', $line))) {
                    $bad[] = 'inline code/style/JS ' . basename($f->getPathname()) . ':' . ($n + 1);
                }
            }
        }
    }
    eq($bad, [], 'unescaped output');
});

test('validator: trims, UTF-8 lengths, drops unknown fields, Arabic errors', function () {
    $v = new Validator(['name' => '  أحمد  ', 'age' => '12', 'junk' => 'x', 'pw' => ' keep '], ['name' => ['required', 'string', 'max:5'], 'age' => ['int'], 'pw' => ['raw']]);
    ok(!$v->fails());
    eq($v->clean(), ['name' => 'أحمد', 'age' => 12, 'pw' => ' keep '], 'cleaned');
    $v = new Validator(['name' => 'أحمد محمد علي', 'e' => 'nope', 'a' => ['x']], ['name' => ['required', 'max:5'], 'e' => ['email'], 'a' => ['required']]);
    ok($v->fails());
    eq(array_keys($v->errors()), ['name', 'e', 'a']);
    $v = new Validator(['name' => "bad\x00byte"], ['name' => ['required']]);
    ok($v->fails(), 'control chars refused');
    $v = new Validator(['name' => "\xff\xfe"], ['name' => ['required']]);
    ok($v->fails(), 'invalid UTF-8 refused');
});

test('db: insert, update, transaction rollback, identifier whitelist, LIKE escaping', function () {
    $db = TestEnv::$db;
    $cid = (int)$db->value("SELECT id FROM clinics WHERE slug = 'main'");
    $id = $db->insert('settings', ['clinic_id' => $cid, 'setting_key' => 't_key', 'setting_value' => 'قيمة']);
    ok($id > 0, 'insert returns id');
    eq($db->value('SELECT setting_value FROM settings WHERE id = ?', [$id]), 'قيمة', 'Arabic round trip');
    eq($db->update('settings', ['setting_value' => 'v2'], ['id' => $id]), 1);
    try {
        $db->transaction(function (Db $d) use ($cid) {
            $d->insert('settings', ['clinic_id' => $cid, 'setting_key' => 't_key2', 'setting_value' => 'x']);
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
    }
    eq((int)$db->value("SELECT COUNT(*) FROM settings WHERE setting_key = 't_key2'"), 0, 'rolled back');
    try {
        $db->insert('settings; DROP TABLE users', ['a' => 1]);
        ok(false, 'bad identifier accepted');
    } catch (RuntimeException) {
    }
    eq(Db::likeEscape('50%_x\\'), '50\\%\\_x\\\\');
    $db->run('DELETE FROM settings WHERE setting_key = ?', ['t_key']);
});

test('errors: exception page hides internals, logs details with a reference', function () {
    $router = new Clinic\Core\Router();
    $router->get('/boom', ['Boom', 'run'])->public();
    $k = new Clinic\Core\Kernel($router, [new Clinic\Http\Middleware\SecurityHeaders(TestEnv::$config), new Clinic\Http\Middleware\Authorize(), new Clinic\Http\Middleware\ValidateInput()], new Clinic\Core\ErrorHandler(new Clinic\Core\View(TestEnv::$root . '/templates'), TestEnv::$logger, TestEnv::$config), fn($c) => new class {
        public function run(): never
        {
            throw new PDOException('SQLSTATE[HY000] secret_table password=hunter2 /var/www/clinic/src/X.php');
        }
    });
    $res = $k->handle(Clinic\Core\Request::make('GET', '/boom'));
    eq($res->status, 500);
    has($res->body, 'رقم المرجع');
    foreach (['SQLSTATE', 'secret_table', 'hunter2', '/var/www'] as $leak) {
        lacks($res->body, $leak);
    }
    preg_match('/<span class="l">([0-9a-f]{8})<\/span>/', $res->body, $m);
    $log = (string)file_get_contents(glob(TestEnv::$storage . '/logs/app-*.log')[0]);
    has($log, $m[1] ?? 'no-ref', 'log has the same reference');
    has($log, 'PDOException');
});

test('security headers on every kind of response', function () {
    $c = new TestClient();
    foreach ([$c->get('/login'), $c->get('/'), $c->get('/nope'), $c->post('/login', [])] as $r) {
        foreach (['Content-Security-Policy', 'X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Cache-Control'] as $h) {
            ok(isset($r->headers[$h]), "$h on {$r->status}");
        }
    }
});
