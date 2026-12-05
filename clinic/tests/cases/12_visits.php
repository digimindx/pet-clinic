<?php
declare(strict_types=1);

/**
 * الفحوصات: بتتفتح من موعد، والنص الطبي بيتخزن مشفّر، والاستقبال يشوف الفحص من غير ما يقرا نصه،
 * والإغلاق مش حذف.
 */

function vs_appointment(int $owner, int $patient, string $time = '09:30'): int
{
    return (int)TestEnv::$db->insert('appointments', [
        'clinic_id' => cl_cid(), 'owner_id' => $owner, 'patient_id' => $patient,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), $time),
        'duration_min' => 30, 'reason' => 'كشف', 'status' => 'booked',
    ]);
}

function vs_form(array $extra = []): array
{
    return $extra + [
        '_csrf' => '', 'weight_g' => '4200', 'follow_up_on' => ap_today(),
        'complaint' => 'بياكل أقل من يومين', 'exam' => 'حرارة 39.2، الجلد سليم',
        'diagnosis' => 'التهاب معوي بسيط', 'treatment' => 'محلول معالجة جفاف 50 مل + مضاد قيء',
        'notes' => 'المتابعة بعد يومين',
    ];
}

test('visits: a booked appointment opens a visit with the client, the animal and the vet already in it', function () {
    ap_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p, '09:30');

    $admin = cl_login();
    $page = $admin->get('/visits/new?appointment_id=' . $appt)->body;
    has($page, 'بسبوسة', 'the animal is on the form');
    has($page, 'سلمى فؤاد', 'the client is on the form');
    has($page, '9:30 ص', 'the appointment time, in 12-hour form');
    has($page, 'name="complaint"');
    has($page, 'name="exam"');
    has($page, 'name="diagnosis"');
    has($page, 'name="treatment"');
    has($page, 'name="follow_up_on"');

    // reception has visit.read only: it may see visits, not write one
    $rec = us_login('recep1', 'Recep-pass-12345');
    eq($rec->get('/visits/new?appointment_id=' . $appt)->status, 403, 'reception cannot open the visit form');
});

test('visits: the clinical text is sealed in the database and only visit.read_clinical reads it back', function () {
    ap_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $t = $admin->token('/visits/new?appointment_id=' . $appt);
    $post = vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt, 'systems' => []]);
    eq($admin->post('/visits', $post)->status, 303, 'the visit is saved');

    $row = TestEnv::$db->all('SELECT * FROM visits ORDER BY id DESC LIMIT 1')[0];
    ok(str_starts_with((string)$row['symptoms_enc'], 'v1:'), 'the complaint is sealed, not plain text');
    ok(str_starts_with((string)$row['diagnosis_enc'], 'v1:'), 'the diagnosis is sealed too');
    ok(!str_contains((string)$row['diagnosis_enc'], 'التهاب'), 'the plain diagnosis is nowhere in the column');
    ok(!str_contains((string)$row['treatment_enc'], 'محلول'), 'nor the treatment');
    eq((int)$row['appointment_id'], $appt, 'the visit is linked to its appointment');
    eq((string)$row['follow_up_on'], ap_today(), 'the follow-up date is stored');
    eq((int)$row['weight_g'], 4200, 'the weight is stored');

    // the vet reads it back on the page
    $show = $admin->get('/visits/' . (int)$row['id'])->body;
    has($show, 'التهاب معوي بسيط', 'the diagnosis is on the page for a clinical reader');
    has($show, 'محلول معالجة جفاف', 'and the treatment');
    has($show, 'بسبوسة');

    // reception: the visit exists, its text does not
    $rec = us_login('recep1', 'Recep-pass-12345');
    $seen = $rec->get('/visits/' . (int)$row['id']);
    eq($seen->status, 200, 'reception may open the visit page');
    has($seen->body, 'بسبوسة');
    lacks($seen->body, 'التهاب معوي', 'but not the diagnosis');
    lacks($seen->body, 'محلول معالجة جفاف', 'and not the treatment');
    has($seen->body, 'visit.read_clinical', 'the page says what is needed to read it');

    // readonly has visit.read too, and no clinical text either
    $ro = us_login('ro1', 'Readonly-pass-123');
    lacks($ro->get('/visits/' . (int)$row['id'])->body, 'التهاب معوي');
});

test('visits: a visit is closed, not deleted, and a closed visit does not take edits', function () {
    ap_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $t = $admin->token('/visits/new?appointment_id=' . $appt);
    $admin->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt]));
    $row = TestEnv::$db->all('SELECT * FROM visits ORDER BY id DESC LIMIT 1')[0];
    $id = (int)$row['id'];
    $sealed = (string)$row['diagnosis_enc'];

    $t = $admin->token('/visits/' . $id);
    eq($admin->post('/visits/' . $id . '/close', ['_csrf' => $t])->status, 303);
    $after = TestEnv::$db->all('SELECT status, closed_at FROM visits WHERE id = ?', [$id])[0];
    eq((string)$after['status'], 'closed');
    ok($after['closed_at'] !== null, 'closed_at is stamped');

    // an edit attempt now changes nothing
    $t = $admin->token('/visits/' . $id);
    $admin->post('/visits/' . $id, vs_form(['_csrf' => $t, 'diagnosis' => 'حاجة تانية خالص']));
    eq((string)TestEnv::$db->value('SELECT diagnosis_enc FROM visits WHERE id = ?', [$id]), $sealed,
        'the sealed diagnosis is untouched after closing');

    // and the record is still there, not deleted
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits WHERE id = ?', [$id]), 1);
});

test('visits: one visit per appointment, and a bad weight or date changes nothing', function () {
    ap_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $t = $admin->token('/visits/new?appointment_id=' . $appt);
    $admin->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt]));
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits'), 1);

    // opening the same appointment again goes to the visit that already exists
    $again = $admin->get('/visits/new?appointment_id=' . $appt);
    eq($again->status, 303, 'no second form for the same appointment');

    // a second POST does not make a second visit either
    $firstId = (int)TestEnv::$db->value('SELECT id FROM visits ORDER BY id DESC LIMIT 1');
    $t = $admin->token('/visits/' . $firstId);
    $admin->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt]));
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits'), 1, 'still one visit');

    // bad weight: refused, nothing written
    $appt2 = vs_appointment($o, $p, '10:30');
    $t = $admin->token('/visits/new?appointment_id=' . $appt2);
    $admin->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt2, 'weight_g' => 'abc']));
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits'), 1, 'a bad weight writes nothing');

    // empty clinical text: refused too
    $t = $admin->token('/visits/new?appointment_id=' . $appt2);
    $admin->post('/visits', ['_csrf' => $t, 'appointment_id' => (string)$appt2, 'weight_g' => '',
        'follow_up_on' => '', 'complaint' => '', 'exam' => '', 'diagnosis' => '', 'treatment' => '', 'notes' => '']);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits'), 1, 'an empty visit writes nothing');
});


test('visits: a doctor sees his own examinations only, while admin and manager see every doctor', function () {
    us_reset(); // also clears the login rate limiter, this test logs in as three different accounts
    ap_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $vet2 = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'vet2'", [cl_cid()]);
    if ($vet2 === 0) {
        $vet2 = TestEnv::user('vet2', 'veterinarian', 'د. سامي', 'Vet-pass-12345');
    }

    $appt = vs_appointment($o, $p);
    $admin = cl_login();
    $t = $admin->token('/visits/new?appointment_id=' . $appt);
    $admin->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt]));
    $id = (int)TestEnv::$db->value('SELECT id FROM visits ORDER BY id DESC LIMIT 1');

    has($admin->get('/visits/' . $id)->body, 'التهاب معوي بسيط', 'admin reads every doctor');

    $other = us_login('vet2', 'Vet-pass-12345');
    $page = $other->get('/visits/' . $id);
    eq($page->status, 200, 'the visit page opens');
    lacks($page->body, 'التهاب معوي بسيط', 'but another doctor diagnosis is not there');
    lacks($page->body, 'محلول معالجة جفاف', 'nor his treatment');
    eq($other->get('/visits/' . $id . '/edit')->status, 404, 'and he cannot open the edit form');
    $t = $other->token('/clients');
    eq($other->post('/visits/' . $id . '/close', ['_csrf' => $t])->status, 404, 'nor close it');

    $appt2 = vs_appointment($o, $p, '11:30');
    TestEnv::$db->run('UPDATE appointments SET vet_user_id = ? WHERE id = ?', [$vet2, $appt2]);
    $t = $other->token('/visits/new?appointment_id=' . $appt2);
    eq($other->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt2]))->status, 303);
    $mine = (int)TestEnv::$db->value('SELECT id FROM visits ORDER BY id DESC LIMIT 1');
    has($other->get('/visits/' . $mine)->body, 'التهاب معوي بسيط', 'his own text is readable');
});

test('visits: an appointment with no animal on it cannot open a visit', function () {
    ap_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $appt = (int)TestEnv::$db->insert('appointments', [
        'clinic_id' => cl_cid(), 'owner_id' => $o, 'patient_id' => null,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), '13:00'),
        'duration_min' => 15, 'reason' => 'استشارة سريعة', 'status' => 'booked',
    ]);

    $admin = cl_login();
    eq($admin->get('/visits/new?appointment_id=' . $appt)->status, 303, 'the form sends him back to the appointments');
    $t = $admin->token('/clients');
    eq($admin->post('/visits', vs_form(['_csrf' => $t, 'appointment_id' => (string)$appt]))->status, 404, 'a direct POST writes nothing');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits WHERE appointment_id = ?', [$appt]), 0, 'no visit row was written');
});
