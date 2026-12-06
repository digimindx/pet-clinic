<?php
declare(strict_types=1);

/**
 * المستخدمون والأدوار: who may open the screens, creating an account, the owner-account guard,
 * the forced password change, resetting a password, and the effect of a role permission change.
 */

function us_cid(): int
{
    return (int)TestEnv::$db->value("SELECT id FROM clinics WHERE slug = 'main'");
}

function us_id(string $username): int
{
    return (int)TestEnv::$db->value('SELECT id FROM users WHERE clinic_id = ? AND username = ?', [us_cid(), $username]);
}

function us_role_id(string $code): int
{
    return (int)TestEnv::$db->value('SELECT id FROM roles WHERE clinic_id = ? AND code = ?', [us_cid(), $code]);
}

function us_perm_id(string $code): int
{
    return (int)TestEnv::$db->value('SELECT id FROM permissions WHERE code = ?', [$code]);
}

function us_login(string $user = 'admin1', string $pass = 'Admin-pass-12345'): TestClient
{
    $c = new TestClient();
    $c->login($user, $pass);
    return $c;
}

/** fresh() plus: drop the users earlier tests created, and the extra role grants they made. */
function us_reset(): void
{
    TestEnv::fresh();
    $cid = us_cid();
    $keep = ['admin1', 'recep1', 'ro1', 'vet1'];
    $rows = TestEnv::$db->all('SELECT id, username FROM users WHERE clinic_id = ?', [$cid]);
    foreach ($rows as $r) {
        if (in_array((string)$r['username'], $keep, true)) {
            continue;
        }
        $id = (int)$r['id'];
        // audit_log and users.created_by point at users, so those rows go first
        TestEnv::$db->run('DELETE FROM audit_log WHERE user_id = ? OR created_by = ?', [$id, $id]);
        TestEnv::$db->run('UPDATE users SET created_by = NULL WHERE created_by = ?', [$id]);
        TestEnv::$db->run('DELETE FROM user_roles WHERE clinic_id = ? AND user_id = ?', [$cid, $id]);
        TestEnv::$db->run('DELETE FROM users WHERE clinic_id = ? AND id = ?', [$cid, $id]);
    }
    TestEnv::$db->run('DELETE FROM user_roles WHERE clinic_id = ? AND user_id NOT IN (SELECT id FROM users)', [$cid]);
    // a permission added by an earlier test must not leak into this one
    TestEnv::$db->run(
        'DELETE FROM role_permissions WHERE clinic_id = ? AND role_id = ? AND permission_id = ?',
        [$cid, us_role_id('receptionist'), us_perm_id('user.manage')]
    );
}

test('users: the screens need user.manage, and a receptionist is refused', function () {
    us_reset();
    $rec = us_login('recep1', 'Recep-pass-12345');
    eq($rec->get('/settings/users')->status, 403);
    eq($rec->get('/settings/users/new')->status, 403);
    eq($rec->get('/settings/roles')->status, 403);

    $a = us_login();
    $r = $a->get('/settings/users');
    eq($r->status, 200);
    has($r->body, 'د. أحمد مبروك');
    has($r->body, 'مالك العيادة');
    eq($a->get('/settings/roles')->status, 200);
    has($a->get('/settings/roles')->body, 'إدارة المستخدمين');
});

test('users: create an account with a role, and it must change the password at first login', function () {
    us_reset();
    $a = us_login();
    $t = $a->token('/settings/users/new');
    $r = $a->post('/settings/users', [
        '_csrf' => $t,
        'username' => 'sara.vet',
        'display_name' => 'د. سارة',
        'email' => 'sara@example.com',
        'role_id' => (string)us_role_id('veterinarian'),
        'password' => 'First-Pass-12345',
        'password_confirm' => 'First-Pass-12345',
    ]);
    eq($r->status, 303);
    eq((string)($r->headers['Location'] ?? ''), '/settings/users');

    $row = TestEnv::$db->one('SELECT * FROM users WHERE clinic_id = ? AND username = ?', [us_cid(), 'sara.vet']);
    ok($row !== null, 'user row created');
    eq((int)$row['must_change_password'], 1);
    eq((string)$row['email'], 'sara@example.com');
    eq((int)TestEnv::$db->value(
        'SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?',
        [(int)$row['id'], us_role_id('veterinarian')]
    ), 1);
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.created'"), 1);

    $n = new TestClient();
    eq($n->login('sara.vet', 'First-Pass-12345')->status, 303);
    $home = $n->get('/');
    eq($home->status, 303);
    eq((string)($home->headers['Location'] ?? ''), '/password/change');
    eq($n->get('/clients')->status, 303, 'nothing else is reachable before the change');
});

test('users: a duplicate username and a mismatched password are refused with Arabic messages', function () {
    us_reset();
    $a = us_login();
    $t = $a->token('/settings/users/new');
    $a->post('/settings/users', [
        '_csrf' => $t,
        'username' => 'admin1',
        'display_name' => 'مكرر',
        'role_id' => (string)us_role_id('readonly'),
        'password' => 'First-Pass-12345',
        'password_confirm' => 'First-Pass-12345',
    ]);
    has($a->get('/settings/users/new')->body, 'اسم المستخدم محجوز في العيادة دي.');

    $t = $a->token('/settings/users/new');
    $a->post('/settings/users', [
        '_csrf' => $t,
        'username' => 'new.person',
        'display_name' => 'شخص جديد',
        'role_id' => (string)us_role_id('readonly'),
        'password' => 'First-Pass-12345',
        'password_confirm' => 'Other-Pass-12345',
    ]);
    has($a->get('/settings/users/new')->body, 'القيمتان غير متطابقتين.');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM users WHERE clinic_id = ? AND username = ?', [us_cid(), 'new.person']), 0);
});

test('users: the last owner account cannot be deactivated or demoted', function () {
    us_reset();
    $cid = us_cid();
    $owner = us_id('admin1');
    $adminRole = us_role_id('admin');

    // nobody changes their own role or state
    $a = us_login();
    $t = $a->token('/settings/users/' . $owner);
    $a->post('/settings/users/' . $owner, [
        '_csrf' => $t, 'display_name' => 'د. أحمد مبروك', 'role_id' => (string)us_role_id('receptionist'), 'active' => '1',
    ]);
    has($a->get('/settings/users/' . $owner)->body, 'مش مسموح تغيّر دورك أو توقف حسابك بنفسك.');
    eq($adminRole, (int)TestEnv::$db->value('SELECT role_id FROM user_roles WHERE user_id = ?', [$owner]));

    // with two owners, one may be deactivated
    $second = TestEnv::user('admin2', 'admin', 'مدير تاني', 'Admin2-pass-12345');
    $b = us_login('admin2', 'Admin2-pass-12345');
    $t = $b->token('/settings/users/' . $owner);
    // no 'active' field at all = the checkbox was cleared = deactivate
    $b->post('/settings/users/' . $owner, [
        '_csrf' => $t, 'display_name' => 'د. أحمد مبروك', 'role_id' => (string)$adminRole,
    ]);
    eq(0, (int)TestEnv::$db->value('SELECT active FROM users WHERE id = ?', [$owner]), 'deactivated while two owners exist');

    // now admin2 is the only active owner: a user with user.manage still cannot demote him
    TestEnv::$db->insert('role_permissions', [
        'clinic_id' => $cid, 'role_id' => us_role_id('receptionist'), 'permission_id' => us_perm_id('user.manage'),
    ]);
    $rec = us_login('recep1', 'Recep-pass-12345');
    $t = $rec->token('/settings/users/' . $second);
    $rec->post('/settings/users/' . $second, [
        '_csrf' => $t, 'display_name' => 'مدير تاني', 'role_id' => (string)us_role_id('readonly'), 'active' => '1',
    ]);
    has($rec->get('/settings/users/' . $second)->body, 'ده حساب مالك العيادة الوحيد. مش مسموح يتوقف أو يتغيّر دوره.');
    eq($adminRole, (int)TestEnv::$db->value('SELECT role_id FROM user_roles WHERE user_id = ?', [$second]));
    eq(1, (int)TestEnv::$db->value('SELECT active FROM users WHERE id = ?', [$second]));
});

test('users: resetting a password forces a change and ends that user\'s open session', function () {
    us_reset();
    $id = TestEnv::user('temp.vet', 'veterinarian', 'طبيب مؤقت', 'Old-Pass-123456');
    $victim = us_login('temp.vet', 'Old-Pass-123456');
    eq($victim->get('/')->status, 200);

    $a = us_login();
    $t = $a->token('/settings/users/' . $id);
    $r = $a->post('/settings/users/' . $id . '/password', [
        '_csrf' => $t, 'password' => 'New-Pass-123456', 'password_confirm' => 'New-Pass-123456',
    ]);
    eq($r->status, 303);
    eq(1, (int)TestEnv::$db->value('SELECT must_change_password FROM users WHERE id = ?', [$id]));
    eq(1, (int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.password_reset'"));

    eq($victim->get('/')->status, 303, 'the old session is dead');

    $n = new TestClient();
    eq($n->login('temp.vet', 'New-Pass-123456')->status, 303);
    eq((string)($n->get('/')->headers['Location'] ?? ''), '/password/change');

    $old = new TestClient();
    eq((string)($old->login('temp.vet', 'Old-Pass-123456')->headers['Location'] ?? ''), '/login');
});

test('roles: a permission change takes effect on the next request', function () {
    us_reset();
    $cid = us_cid();
    $rid = us_role_id('receptionist');
    $rec = us_login('recep1', 'Recep-pass-12345');
    eq($rec->get('/clients/new')->status, 200);

    $keep = [];
    foreach (TestEnv::$db->all('SELECT permission_id FROM role_permissions WHERE clinic_id = ? AND role_id = ?', [$cid, $rid]) as $row) {
        if ((int)$row['permission_id'] !== us_perm_id('owner.write')) {
            $keep[] = (string)(int)$row['permission_id'];
        }
    }
    $a = us_login();
    $t = $a->token('/settings/roles?role=' . $rid);
    $r = $a->post('/settings/roles', ['_csrf' => $t, 'role_id' => (string)$rid, 'permissions' => $keep]);
    eq($r->status, 303);
    eq(0, (int)TestEnv::$db->value(
        'SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? AND p.code = ?',
        [$rid, 'owner.write']
    ));
    eq($rec->get('/clients/new')->status, 403, 'the same session lost the right immediately');
    eq($rec->get('/clients')->status, 200, 'reading clients still works');

    // put it back so the other cases are unaffected
    TestEnv::$db->insert('role_permissions', ['clinic_id' => $cid, 'role_id' => $rid, 'permission_id' => us_perm_id('owner.write')]);
    eq($rec->get('/clients/new')->status, 200);
});

test('roles: the owner role keeps user.manage, and the last role granting it cannot drop it', function () {
    us_reset();
    $cid = us_cid();
    $adminRole = us_role_id('admin');
    $manageId = us_perm_id('user.manage');

    $all = [];
    foreach (TestEnv::$db->all('SELECT id FROM permissions ORDER BY id') as $row) {
        if ((int)$row['id'] !== $manageId) {
            $all[] = (string)(int)$row['id'];
        }
    }
    $a = us_login();
    $t = $a->token('/settings/roles?role=' . $adminRole);
    $a->post('/settings/roles', ['_csrf' => $t, 'role_id' => (string)$adminRole, 'permissions' => $all]);
    has($a->get('/settings/roles?role=' . $adminRole)->body, 'دور مالك العيادة لازم يفضل معاه صلاحية إدارة المستخدمين.');
    eq(1, (int)TestEnv::$db->value(
        'SELECT COUNT(*) FROM role_permissions WHERE clinic_id = ? AND role_id = ? AND permission_id = ?',
        [$cid, $adminRole, $manageId]
    ));

    // receptionist holds user.manage, and no active user holds it through another role
    $recRole = us_role_id('receptionist');
    TestEnv::$db->insert('role_permissions', ['clinic_id' => $cid, 'role_id' => $recRole, 'permission_id' => $manageId]);
    TestEnv::$db->run("UPDATE users SET active = 0 WHERE username IN ('admin1', 'admin2')");
    $rec = us_login('recep1', 'Recep-pass-12345');
    $keep = [];
    foreach (TestEnv::$db->all('SELECT permission_id FROM role_permissions WHERE clinic_id = ? AND role_id = ?', [$cid, $recRole]) as $row) {
        if ((int)$row['permission_id'] !== $manageId) {
            $keep[] = (string)(int)$row['permission_id'];
        }
    }
    $t = $rec->token('/settings/roles?role=' . $recRole);
    $rec->post('/settings/roles', ['_csrf' => $t, 'role_id' => (string)$recRole, 'permissions' => $keep]);
    has($rec->get('/settings/roles?role=' . $recRole)->body, 'لو شلت صلاحية إدارة المستخدمين من الدور ده');
    eq(1, (int)TestEnv::$db->value(
        'SELECT COUNT(*) FROM role_permissions WHERE clinic_id = ? AND role_id = ? AND permission_id = ?',
        [$cid, $recRole, $manageId]
    ));

    TestEnv::$db->run('UPDATE users SET active = 1');
    TestEnv::$db->run('DELETE FROM role_permissions WHERE clinic_id = ? AND role_id = ? AND permission_id = ?', [$cid, $recRole, $manageId]);
});

test('roles: the seeded manager role runs the clinic but cannot manage users', function () {
    us_reset();
    $cid = us_cid();
    $mid = (int)TestEnv::$db->value("SELECT id FROM roles WHERE clinic_id = ? AND code = 'manager'", [$cid]);
    ok($mid > 0, 'the manager role exists in the seed');

    $codes = [];
    foreach (TestEnv::$db->all(
        'SELECT p.code FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.clinic_id = ? AND rp.role_id = ?',
        [$cid, $mid]
    ) as $r) {
        $codes[] = (string)$r['code'];
    }
    eq(20, count($codes), 'twenty operational permissions');
    ok(in_array('owner.write', $codes, true) && in_array('patient.write', $codes, true) && in_array('invoice.create', $codes, true), 'operational rights present');
    ok(!in_array('visit.read_all', $codes, true), 'the manager does not read every doctor examinations');
    ok(!in_array('user.manage', $codes, true), 'no user.manage');
    ok(!in_array('settings.manage', $codes, true), 'no settings.manage');
    ok(!in_array('audit.view', $codes, true), 'no audit access');

    TestEnv::user('mgr1', 'manager', 'مدير العيادة', 'Manager-pass-12345');
    $m = us_login('mgr1', 'Manager-pass-12345');
    eq($m->get('/clients')->status, 200);
    eq($m->get('/clients/new')->status, 200);
    eq($m->get('/settings/users')->status, 403);
    eq($m->get('/settings/roles')->status, 403);

    $a = us_login();
    has($a->get('/settings/roles?role=' . $mid)->body, 'صلاحيات دور مدير');
});
