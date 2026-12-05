<?php
declare(strict_types=1);

/**
 * المظهر والتنبيهات: وضع فاتح/غامق لكل مستخدم، لون العيادة وشعارها للمالك فقط، وجرس تنبيهات بعدّاد.
 */

function ap_theme(string $username): string
{
    return (string)TestEnv::$db->value('SELECT theme FROM users WHERE clinic_id = ? AND username = ?', [cl_cid(), $username]);
}

function ap_badge(string $body): int
{
    return preg_match('/id="bellcount"[^>]*>(\d+|\d+\+)</', $body, $m) === 1 ? (int)$m[1] : 0;
}

test('theme: light by default, dark saves on that user only, and the page carries it', function () {
    $c = cl_login();
    has($c->get('/clients')->body, 'data-theme="light"', 'a fresh user starts on light');

    $t = $c->token('/clients');
    eq($c->post('/theme', ['_csrf' => $t, 'theme' => 'dark', 'back' => '/clients'])->status, 303);
    eq(ap_theme('admin1'), 'dark', 'the choice is stored on the user row');
    has($c->get('/clients')->body, 'data-theme="dark"', 'the very next page is dark');

    $again = cl_login();
    has($again->get('/')->body, 'data-theme="dark"', 'still dark after logging in again');
    eq(ap_theme('recep1'), 'light', 'another user keeps his own choice');
    $rec = us_login('recep1', 'Recep-pass-12345');
    has($rec->get('/clients')->body, 'data-theme="light"', 'and sees it on his own pages');

    $t = $c->token('/clients');
    $c->post('/theme', ['_csrf' => $t, 'theme' => 'system', 'back' => '/clients']);
    eq(ap_theme('admin1'), 'system');
    has($c->get('/clients')->body, 'data-theme="auto"');
});

test('theme: an unknown value changes nothing, and a post without the token is refused', function () {
    $c = cl_login();
    $before = ap_theme('admin1');
    $t = $c->token('/clients');
    $c->post('/theme', ['_csrf' => $t, 'theme' => 'neon', 'back' => '/clients']);
    eq(ap_theme('admin1'), $before, 'neon is not a theme');

    $r = $c->post('/theme', ['theme' => 'dark']);
    ok($r->status !== 303, 'no CSRF token, no change');
    eq(ap_theme('admin1'), $before);

    $t = $c->token('/clients');
    $r = $c->post('/theme', ['_csrf' => $t, 'theme' => 'dark', 'back' => '//evil.example/x']);
    eq($r->status, 303);
    eq($r->headers['Location'] ?? '', url('/'), 'an outside path falls back to the dashboard');
    eq(ap_theme('admin1'), 'dark');
});

test('bell: a due vaccination raises a badge, marking read clears it, and each user has his own', function () {
    fu_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    fu_vacc($p, 'السعار', -400, -3);

    $c = cl_login();
    $body = $c->get('/clients')->body;
    has($body, 'تطعيمات متأخرة', 'the dropdown names the item');
    ok(ap_badge($body) > 0, 'the badge counts it');

    $rec = us_login('recep1', 'Recep-pass-12345');
    ok(ap_badge($rec->get('/clients')->body) > 0, 'unread for everyone until each one marks it');

    $t = $c->token('/clients');
    eq($c->post('/notifications/read', ['_csrf' => $t, 'back' => '/clients'])->status, 303);
    has($c->get('/clients')->body, 'id="bellcount" hidden', 'the badge is gone for the user who read it');
    ok(ap_badge($rec->get('/clients')->body) > 0, 'and still there for the other one');
    ok((int)TestEnv::$db->value('SELECT COUNT(*) FROM notification_reads WHERE clinic_id = ?', [cl_cid()]) >= 1, 'read state is stored per user');
});

test('bell: the password item shows to the owner only, not to reception', function () {
    fu_reset();
    TestEnv::$db->run("UPDATE users SET must_change_password = 1 WHERE clinic_id = ? AND username = 'recep1'", [cl_cid()]);

    $admin = cl_login();
    has($admin->get('/settings/users')->body, 'حسابات لم تغيّر كلمة المرور');

    $rec = us_login('recep1', 'Recep-pass-12345');
    lacks($rec->get('/')->body, 'حسابات لم تغيّر كلمة المرور', 'reception cannot manage users, so it is not his notification');
});

test('accent: the owner picks the clinic colour, and no other role can', function () {
    $c = cl_login();
    $t = $c->token('/settings');
    eq($c->post('/settings/accent', ['_csrf' => $t, 'accent' => 'violet'])->status, 303);
    eq((string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'accent'", [cl_cid()]), 'violet');
    has($c->get('/clients')->body, 'data-accent="violet"', 'every user gets the clinic colour');

    $t = $c->token('/settings');
    $c->post('/settings/accent', ['_csrf' => $t, 'accent' => 'chartreuse']);
    eq((string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'accent'", [cl_cid()]), 'violet', 'only a palette value is accepted');

    $rec = us_login('recep1', 'Recep-pass-12345');
    eq($rec->get('/settings')->status, 403, 'reception cannot open the settings screen at all');
    $t = $rec->token('/clients');
    eq($rec->post('/settings/accent', ['_csrf' => $t, 'accent' => 'blue'])->status, 403, 'nor post the colour');
    eq($rec->post('/settings/logo', ['_csrf' => $t])->status, 403, 'nor the logo');
});

test('logo: the type is checked from the file itself, a real image is stored and served, and the name gives way to it', function () {
    $c = cl_login();
    $dir = dirname(__DIR__, 2) . '/storage/branding';
    @mkdir($dir, 0770, true);

    $bad = tempnam(sys_get_temp_dir(), 'logo') . '.png';
    file_put_contents($bad, "not an image\n");
    $_FILES['logo'] = ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $bad, 'error' => UPLOAD_ERR_OK, 'size' => filesize($bad)];
    putenv('CLINIC_TEST_UPLOAD=1');
    $t = $c->token('/settings');
    $c->post('/settings/logo', ['_csrf' => $t, 'logo_action' => 'save']);
    eq((string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'logo_file'", [cl_cid()]), '', 'a fake png is refused');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/AF/2wAAAABJRU5ErkJggg==');
    $good = tempnam(sys_get_temp_dir(), 'logo') . '.png';
    file_put_contents($good, $png);
    $_FILES['logo'] = ['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $good, 'error' => UPLOAD_ERR_OK, 'size' => filesize($good)];
    $t = $c->token('/settings');
    eq($c->post('/settings/logo', ['_csrf' => $t, 'logo_action' => 'save'])->status, 303);
    $stored = (string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'logo_file'", [cl_cid()]);
    ok(preg_match('/^logo-[a-f0-9]{16}\.png$/', $stored) === 1, 'stored under a random name');
    ok(is_file($dir . '/' . $stored), 'the file exists in storage/branding, not in public/');
    ok(!is_file(dirname(__DIR__, 2) . '/public/' . $stored), 'nothing landed in the web root');

    $img = $c->get('/logo');
    eq($img->status, 200);
    eq($img->headers['Content-Type'] ?? '', 'image/png');
    has($c->get('/clients')->body, 'src="' . url('/logo') . '"', 'the sidebar shows the logo instead of the name');

    $t = $c->token('/settings');
    $c->post('/settings/logo', ['_csrf' => $t, 'logo_action' => 'remove']);
    eq((string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'logo_file'", [cl_cid()]), '');
    ok(!is_file($dir . '/' . $stored), 'the file is deleted too');
    has($c->get('/clients')->body, '<div class="brand">', 'the clinic name is back');

    unset($_FILES['logo']);
    putenv('CLINIC_TEST_UPLOAD');
    @unlink($bad);
    @unlink($good);
});
