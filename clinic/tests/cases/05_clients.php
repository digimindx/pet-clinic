<?php
declare(strict_types=1);

use Clinic\Core\Clock;
use Clinic\Core\Db;

/**
 * العملاء والحيوانات: the module's own tests. Each test starts from an empty owners/patients/visits set,
 * because TestEnv::fresh() only resets users, sessions and rate limits.
 */

function cl_cid(): int
{
    return (int)TestEnv::$db->value("SELECT id FROM clinics WHERE slug = 'main'");
}

function cl_admin_id(): int
{
    return (int)TestEnv::$db->value("SELECT id FROM users WHERE username = 'admin1'");
}

function cl_reset(): void
{
    foreach (['visits', 'patients', 'owners'] as $t) {
        TestEnv::$db->run('DELETE FROM ' . $t);
    }
}

function cl_owner(string $name, string $phone, ?string $email = null): int
{
    return TestEnv::$db->insert('owners', [
        'clinic_id' => cl_cid(),
        'full_name' => $name,
        'phone_mobile' => $phone,
        'email' => $email,
        'registered_on' => '2026-01-15',
    ]);
}

function cl_patient(int $ownerId, string $name, string $speciesCode = 'dog', ?string $microchip = null): int
{
    $cid = cl_cid();
    $speciesId = (int)TestEnv::$db->value('SELECT id FROM species WHERE clinic_id = ? AND code = ?', [$cid, $speciesCode]);
    return TestEnv::$db->insert('patients', [
        'clinic_id' => $cid,
        'owner_id' => $ownerId,
        'name' => $name,
        'species_id' => $speciesId,
        'sex' => 'female',
        'microchip_no' => $microchip,
    ]);
}

function cl_visit(int $patientId, string $at, int $weightG, string $diagnosis): int
{
    return TestEnv::$db->insert('visits', [
        'clinic_id' => cl_cid(),
        'patient_id' => $patientId,
        'vet_user_id' => cl_admin_id(),
        'visit_at' => $at,
        'weight_g' => $weightG,
        'diagnosis_enc' => $diagnosis,
        'status' => 'closed',
    ]);
}

function cl_login(string $user = 'admin1', string $pass = 'Admin-pass-12345'): TestClient
{
    $c = new TestClient();
    $c->login($user, $pass);
    return $c;
}

// ---------------------------------------------------------------------------------------------

test('clients: list needs a login; readonly may look but not add', function () {
    cl_reset();
    $anon = new TestClient();
    $r = $anon->get('/clients');
    eq($r->status, 303);
    has($r->headers['Location'] ?? '', '/login');

    $ro = cl_login('ro1', 'Readonly-pass-123');
    eq($ro->get('/clients')->status, 200);
    has($ro->last->body, 'العملاء والحيوانات');
    eq($ro->get('/clients/new')->status, 403);
    eq($ro->get('/clients/1/edit')->status, 403);
});

test('clients: create normalises the phone, stamps registered_on and audits', function () {
    cl_reset();
    $c = cl_login();
    $t = $c->token('/clients/new');
    $r = $c->post('/clients', [
        '_csrf' => $t,
        'full_name' => 'منى سعيد',
        'phone_mobile' => '0100 123 4567',
        'phone_alt' => '',
        'email' => 'Mona@Example.com',
        'address' => 'القاهرة، مدينة نصر',
        'notes' => '',
    ]);
    eq($r->status, 303);
    ok((bool)preg_match('~/clients/\d+$~', (string)($r->headers['Location'] ?? '')), 'redirects to the client page');

    $row = TestEnv::$db->one('SELECT * FROM owners WHERE clinic_id = ? ORDER BY id DESC LIMIT 1', [cl_cid()]);
    ok($row !== null, 'owner row exists');
    eq($row['phone_mobile'], '01001234567');
    eq($row['phone_alt'], null);
    eq($row['email'], 'mona@example.com');
    eq((string)$row['registered_on'], (new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo')))->format('Y-m-d'));
    eq((int)$row['created_by'], cl_admin_id());
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'owner.created' AND entity = 'owner' AND entity_id = ?", [(int)$row['id']]), 1);
});

test('clients: validation sends the form back with Arabic messages and the typed values', function () {
    cl_reset();
    $c = cl_login();
    $t = $c->token('/clients/new');
    $r = $c->post('/clients', ['_csrf' => $t, 'full_name' => '', 'phone_mobile' => '01001234567']);
    eq($r->status, 303);
    has((string)($r->headers['Location'] ?? ''), '/clients/new');
    $page = $c->get('/clients/new')->body;
    has($page, 'هذا الحقل مطلوب.');
    has($page, 'value="01001234567"');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM owners WHERE clinic_id = ?', [cl_cid()]), 0);
});

test('clients: search finds by name, by phone and by the animal name, case-insensitive', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    cl_owner('أحمد فتحي', '01112223334');
    cl_patient($mona, 'Luna');
    $c = cl_login();
    foreach (['منى', '01001234567', 'Luna', 'LUNA'] as $q) {
        $body = $c->get('/clients?q=' . rawurlencode($q))->body;
        has($body, 'منى سعيد', 'query ' . $q);
        lacks($body, 'أحمد فتحي', 'query ' . $q);
    }
    $body = $c->get('/clients?q=zzz')->body;
    lacks($body, 'منى سعيد');
    has($body, 'مفيش نتائج');
});

test('clients: a search for % does not match everything', function () {
    cl_reset();
    cl_owner('منى سعيد', '01001234567');
    $c = cl_login();
    lacks($c->get('/clients?q=%25')->body, 'منى سعيد');
});

test('clients: a duplicate email is refused with a message', function () {
    cl_reset();
    cl_owner('منى سعيد', '01001234567', 'mona@example.com');
    $c = cl_login();
    $t = $c->token('/clients/new');
    $r = $c->post('/clients', ['_csrf' => $t, 'full_name' => 'أحمد فتحي', 'phone_mobile' => '01112223334', 'email' => 'mona@example.com']);
    eq($r->status, 303);
    has((string)($r->headers['Location'] ?? ''), '/clients/new');
    has($c->get('/clients/new')->body, 'هذا البريد مسجّل لعميل آخر.');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM owners WHERE clinic_id = ?', [cl_cid()]), 1);
});

test('clients: the page shows the animals and their visits, without clinical text', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($mona, 'Luna');
    // 20:30 UTC is 22:30 in Cairo: the page must show the clinic's time, not UTC.
    cl_visit($luna, '2026-11-20 20:30:00', 12500, 'SECRET-DIAGNOSIS');
    $c = cl_login();
    $body = $c->get('/clients/' . $mona)->body;
    has($body, 'Luna');
    // ...and the clock says ص/م: 22:30 is 10:30 م.
    has($body, '2026-11-20 · 10:30 م');
    has($body, '12.5 كجم');
    has($body, 'د. أحمد مبروك');
    lacks($body, 'SECRET-DIAGNOSIS');
});

test('animals: add an animal, and a breed from another species is refused', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $cid = cl_cid();
    $dog = (int)TestEnv::$db->value("SELECT id FROM species WHERE clinic_id = ? AND code = 'dog'", [$cid]);
    $catBreed = (int)TestEnv::$db->value(
        'SELECT b.id FROM breeds b JOIN species s ON s.clinic_id = b.clinic_id AND s.id = b.species_id'
        . " WHERE b.clinic_id = ? AND s.code = 'cat' ORDER BY b.id LIMIT 1",
        [$cid]
    );
    ok($catBreed > 0, 'the seed has at least one cat breed');
    $c = cl_login();

    $t = $c->token('/clients/' . $mona . '/animals/new');
    $bad = $c->post('/clients/' . $mona . '/animals', [
        '_csrf' => $t, 'name' => 'Luna', 'species_id' => (string)$dog, 'breed_id' => (string)$catBreed, 'sex' => 'female',
    ]);
    eq($bad->status, 303);
    has((string)($bad->headers['Location'] ?? ''), '/clients/' . $mona . '/animals/new');
    has($c->get('/clients/' . $mona . '/animals/new')->body, 'السلالة المختارة لا تنتمي لهذا النوع.');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM patients WHERE clinic_id = ?', [$cid]), 0);

    $t = $c->token('/clients/' . $mona . '/animals/new');
    $ok = $c->post('/clients/' . $mona . '/animals', [
        '_csrf' => $t, 'name' => 'Luna', 'species_id' => (string)$dog, 'sex' => 'female',
        'birth_date' => '2021-03-12', 'microchip_no' => '981020000123456', 'neutered' => '1',
        'breed_text' => 'بلدي مختلط',
    ]);
    eq($ok->status, 303);
    $row = TestEnv::$db->one('SELECT * FROM patients WHERE clinic_id = ? ORDER BY id DESC LIMIT 1', [$cid]);
    ok($row !== null, 'patient row exists');
    eq($row['name'], 'Luna');
    eq((string)$row['birth_date'], '2021-03-12');
    eq((int)$row['neutered'], 1);
    eq($row['breed_text'], 'بلدي مختلط');
    eq($row['breed_id'], null);
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'patient.created'"), 1);
});

test('animals: a future birth date and a taken microchip are refused', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $cid = cl_cid();
    $dog = (string)(int)TestEnv::$db->value("SELECT id FROM species WHERE clinic_id = ? AND code = 'dog'", [$cid]);
    cl_patient($mona, 'Mishmish', 'dog', '111111111111111');
    $c = cl_login();

    $t = $c->token('/clients/' . $mona . '/animals/new');
    $c->post('/clients/' . $mona . '/animals', [
        '_csrf' => $t, 'name' => 'Luna', 'species_id' => $dog, 'sex' => 'female',
        'birth_date' => '2099-01-01', 'microchip_no' => '111111111111111',
    ]);
    $page = $c->get('/clients/' . $mona . '/animals/new')->body;
    has($page, 'تاريخ الميلاد لا يكون في المستقبل.');
    has($page, 'رقم المايكروشيب مسجّل لحيوان آخر.');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM patients WHERE clinic_id = ?', [$cid]), 1);
});

test('animals: the breed list follows the chosen species', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $cid = cl_cid();
    $dog = (int)TestEnv::$db->value("SELECT id FROM species WHERE clinic_id = ? AND code = 'dog'", [$cid]);
    $cat = (int)TestEnv::$db->value("SELECT id FROM species WHERE clinic_id = ? AND code = 'cat'", [$cid]);
    $dogBreed = (int)TestEnv::$db->value('SELECT id FROM breeds WHERE clinic_id = ? AND species_id = ? ORDER BY id LIMIT 1', [$cid, $dog]);
    $catBreed = (int)TestEnv::$db->value('SELECT id FROM breeds WHERE clinic_id = ? AND species_id = ? ORDER BY id LIMIT 1', [$cid, $cat]);
    ok($dogBreed > 0 && $catBreed > 0, 'the seed has a breed for each species');
    cl_patient($mona, 'Rex', 'dog');
    $c = cl_login();

    // No species picked yet: the full list stays grouped by species, so the form still works with JavaScript off.
    $page = $c->get('/clients/' . $mona . '/animals/new')->body;
    has($page, '<optgroup');
    has($page, 'data-breeds=');

    // A saved dog: the select offers that species' breeds only; the data map still carries every breed for the browser.
    $id = (int)TestEnv::$db->value('SELECT id FROM patients WHERE clinic_id = ? ORDER BY id DESC LIMIT 1', [$cid]);
    $edit = $c->get('/animals/' . $id . '/edit')->body;
    has($edit, 'value="' . $dogBreed . '"');
    lacks($edit, '<option value="' . $catBreed . '"');
    has($edit, 'القائمة مقصورة على سلالات النوع المختار.');
});

test('animals: edit updates the record and writes an audit row', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($mona, 'Luna');
    $c = cl_login();
    $form = $c->get('/animals/' . $luna . '/edit')->body;
    has($form, 'تعديل الحيوان');
    has($form, 'value="Luna"');

    $cid = cl_cid();
    $dog = (string)(int)TestEnv::$db->value("SELECT id FROM species WHERE clinic_id = ? AND code = 'dog'", [$cid]);
    $t = $c->token('/animals/' . $luna . '/edit');
    $r = $c->post('/animals/' . $luna, [
        '_csrf' => $t, 'name' => 'Luna', 'species_id' => $dog, 'sex' => 'male', 'color' => 'بني',
    ]);
    eq($r->status, 303);
    has((string)($r->headers['Location'] ?? ''), '/clients/' . $mona);
    $row = TestEnv::$db->one('SELECT * FROM patients WHERE id = ?', [$luna]);
    eq($row['sex'], 'male');
    eq($row['color'], 'بني');
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'patient.updated' AND entity_id = ?", [$luna]), 1);
    // The audit row records field names, never the values typed.
    $details = (string)TestEnv::$db->value("SELECT details FROM audit_log WHERE action = 'patient.updated' LIMIT 1");
    lacks($details, 'بني');
});

test('clients: another clinic\'s client is 404 and never appears in the list', function () {
    cl_reset();
    $cid = cl_cid();
    $other = TestEnv::$db->insert('clinics', ['slug' => 'other', 'name' => 'عيادة تانية']);
    $foreign = TestEnv::$db->insert('owners', ['clinic_id' => $other, 'full_name' => 'عميل عيادة تانية', 'phone_mobile' => '01099998888', 'registered_on' => '2026-01-01']);
    cl_owner('منى سعيد', '01001234567');
    $c = cl_login();
    eq($c->get('/clients/' . $foreign)->status, 404);
    eq($c->get('/clients/' . $foreign . '/edit')->status, 404);
    lacks($c->get('/clients')->body, 'عميل عيادة تانية');
    TestEnv::$db->run('DELETE FROM owners WHERE clinic_id = ?', [$other]);
    TestEnv::$db->run('DELETE FROM clinics WHERE slug = ?', ['other']);
    ok($cid > 0);
});

test('clients: 26 clients paginate at 25 per page', function () {
    cl_reset();
    for ($i = 1; $i <= 26; $i++) {
        cl_owner('عميل ' . str_pad((string)$i, 2, '0', STR_PAD_LEFT), '0100000' . str_pad((string)$i, 4, '0', STR_PAD_LEFT));
    }
    $c = cl_login();
    $p1 = $c->get('/clients')->body;
    has($p1, 'صفحة 1 من 2');
    lacks($p1, 'عميل 26');
    $p2 = $c->get('/clients?page=2')->body;
    has($p2, 'عميل 26');
    has($p2, 'صفحة 2 من 2');
});

test('clients: a name with HTML is escaped on the list and on the page', function () {
    cl_reset();
    $id = cl_owner('<script>alert(1)</script>', '01001234567');
    $c = cl_login();
    foreach (['/clients', '/clients/' . $id] as $path) {
        $body = $c->get($path)->body;
        has($body, '&lt;script&gt;alert(1)&lt;/script&gt;', $path);
        lacks($body, '<script>alert(1)</script>', $path);
    }
});

test('clients: POST without a CSRF token is refused and writes nothing', function () {
    cl_reset();
    $c = cl_login();
    $r = $c->post('/clients', ['full_name' => 'منى سعيد', 'phone_mobile' => '01001234567']);
    eq($r->status, 403);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM owners WHERE clinic_id = ?', [cl_cid()]), 0);
});

test('dashboard: the client and animal cards show real counts, clinic-scoped', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $gone = cl_owner('عميل محذوف', '01001234568');
    cl_patient($mona, 'Luna');
    cl_patient($mona, 'Mishmish');
    cl_patient($gone, 'Ghost');
    TestEnv::$db->update('owners', ['deleted_at' => '2026-01-01 00:00:00'], ['id' => $gone]);

    $c = cl_login();
    $body = $c->get('/')->body;
    ok(preg_match('/data-kpi="clients">([0-9]+)</', $body, $m) === 1, 'clients card present');
    eq($m[1], '1', 'one active client, the soft-deleted one is not counted');
    ok(preg_match('/data-kpi="animals">([0-9]+)</', $body, $m2) === 1, 'animals card present');
    eq($m2[1], '2', 'only animals of active clients');
});

test('clients: status is a state, not a delete: filter, toggle, still searchable', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $old = cl_owner('عميل قديم', '01009876543');
    cl_patient($mona, 'Luna');
    cl_patient($old, 'Rex');
    $c = cl_login();

    // everyone starts active
    eq('active', (string)TestEnv::$db->value('SELECT status FROM owners WHERE id = ?', [$mona]));

    // toggle one to inactive from the client page
    $t = $c->token('/clients/' . $old);
    $r = $c->post('/clients/' . $old . '/status', ['_csrf' => $t, 'status' => 'inactive']);
    eq($r->status, 303);
    eq('inactive', (string)TestEnv::$db->value('SELECT status FROM owners WHERE id = ?', [$old]));
    eq(1, (int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'owner.status_changed'"));
    // the row is still there: nothing was deleted
    eq(0, (int)TestEnv::$db->value('SELECT COUNT(*) FROM owners WHERE id = ? AND deleted_at IS NOT NULL', [$old]));
    eq(1, (int)TestEnv::$db->value('SELECT COUNT(*) FROM patients WHERE owner_id = ?', [$old]));

    // the list shows both by default, and the filter narrows it
    $all = $c->get('/clients')->body;
    has($all, 'منى سعيد');
    has($all, 'عميل قديم');
    has($all, 'غير نشط');
    $act = $c->get('/clients?status=active')->body;
    has($act, 'منى سعيد');
    lacks($act, 'عميل قديم');
    $ina = $c->get('/clients?status=inactive')->body;
    has($ina, 'عميل قديم');
    lacks($ina, 'منى سعيد');

    // an inactive client is still findable by name and by animal name
    has($c->get('/clients?q=' . rawurlencode('عميل قديم'))->body, 'عميل قديم');
    has($c->get('/clients?q=' . rawurlencode('Rex'))->body, 'عميل قديم');

    // and it comes back
    $t = $c->token('/clients/' . $old);
    $c->post('/clients/' . $old . '/status', ['_csrf' => $t, 'status' => 'active']);
    eq('active', (string)TestEnv::$db->value('SELECT status FROM owners WHERE id = ?', [$old]));
    has($c->get('/clients?status=active')->body, 'عميل قديم');
});

test('clients: the status toggle needs owner.write and a known value', function () {
    cl_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $ro = new TestClient();
    $ro->login('ro1', 'Readonly-pass-123');
    $t = $ro->token('/clients/' . $mona);
    eq($ro->post('/clients/' . $mona . '/status', ['_csrf' => $t, 'status' => 'inactive'])->status, 403);
    eq('active', (string)TestEnv::$db->value('SELECT status FROM owners WHERE id = ?', [$mona]));

    $c = cl_login();
    $t = $c->token('/clients/' . $mona);
    $c->post('/clients/' . $mona . '/status', ['_csrf' => $t, 'status' => 'deleted']);
    eq('active', (string)TestEnv::$db->value('SELECT status FROM owners WHERE id = ?', [$mona]), 'an unknown value changes nothing');
});
