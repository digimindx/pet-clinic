<?php
declare(strict_types=1);

/**
 * الفحوصات: بتتفتح من موعد، وبتتمشي على خطوات (wizard) كل خطوة شاشة، والمسودة محفوظة من أول خطوة،
 * والنص الطبي مشفّر، وكل طبيب بيشوف فحوصاته هو بس، والإغلاق مش حذف.
 */

function vs_reset(): void
{
    foreach (['visit_attachments', 'visit_addenda', 'visit_medications', 'visit_systems',
              'vaccination_followups', 'vaccinations', 'visits', 'appointments', 'patients', 'owners'] as $t) {
        TestEnv::$db->run('DELETE FROM ' . $t);
    }
}

function vs_appointment(int $owner, int $patient, string $time = '09:30'): int
{
    return (int)TestEnv::$db->insert('appointments', [
        'clinic_id' => cl_cid(), 'owner_id' => $owner, 'patient_id' => $patient,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), $time),
        'duration_min' => 30, 'reason' => 'كشف', 'status' => 'booked',
    ]);
}

/** GET /visits/new?appointment_id=N → معرّف الفحص من الـ Location (wizard/1). */
function vs_start($client, int $appt): int
{
    $res = $client->get('/visits/new?appointment_id=' . $appt);
    if (!preg_match('~/visits/([0-9]+)/wizard/1$~', (string)($res->headers['Location'] ?? ''), $m)) {
        throw new AssertionFailed('the appointment did not open a visit wizard: ' . (string)($res->headers['Location'] ?? ''));
    }
    return (int)$m[1];
}

/** يحفظ خطوة: بياخد التوكن من صفحتها وبعدين يبعت الحقول. */
function vs_step($client, int $id, int $step, array $fields = [])
{
    $t = $client->token('/visits/' . $id . '/wizard/' . $step);
    return $client->post('/visits/' . $id . '/wizard/' . $step, $fields + ['_csrf' => $t]);
}

/** يمشي الفحص كله لحد الإغلاق، وبيرجع معرّفه. */
function vs_complete($client, int $appt, array $over = []): int
{
    $id = vs_start($client, $appt);
    vs_step($client, $id, 1, ['weight_g' => '4200', 'temp_c' => '39.2', 'heart_rate' => '120',
        'resp_rate' => '28', 'mucous' => 'وردي', 'crt' => 'أقل من ثانيتين', 'hydration' => 'جفاف بسيط',
        'bcs' => '5', 'pain' => '3']);
    vs_step($client, $id, 2, ['complaint' => 'بياكل أقل من يومين', 'exam' => 'حرارة عالية، الجلد سليم', 'systems' => []]);
    vs_step($client, $id, 3, ['diagnosis' => 'التهاب معوي بسيط', 'treatment' => 'محلول معالجة جفاف 50 مل',
        'notes' => 'المتابعة بعد يومين']);
    vs_step($client, $id, 4, ['meds' => [
        ['name' => 'أموكسيسيلين', 'dose' => '0.5 مل', 'route' => 'PO', 'freq' => 'كل 12 ساعة', 'days' => '5', 'qty' => '10'],
        ['name' => 'محلول جفاف', 'dose' => '50 مل', 'route' => 'SC', 'freq' => 'مرة واحدة', 'days' => '1', 'qty' => '1', 'injected' => '1'],
    ]]);
    vs_step($client, $id, 5, []);
    vs_step($client, $id, 6, []);
    vs_step($client, $id, 7, $over + ['follow_up_on' => '']);
    return $id;
}

// ---------------------------------------------------------------------------------------------

test('visits: «ابدأ الفحص» يفتح wizard على الخطوة الأولى، بمؤشر تقدم وباسم الحيوان', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p, '09:30');

    $admin = cl_login();
    $res = $admin->get('/visits/new?appointment_id=' . $appt);
    eq($res->status, 303, 'the appointment opens the wizard');
    $id = vs_start($admin, $appt);
    ok($id > 0, 'the draft visit exists from the first step');

    $page = $admin->get('/visits/' . $id . '/wizard/1')->body;
    has($page, 'بسبوسة', 'the animal is on the step');
    has($page, 'خطوة <b>1</b> من 7', 'the progress says step 1 of 7');
    has($page, 'aria-valuenow="1"', 'the progress bar reports the step');
    has($page, 'العلامات الحيوية');
    has($page, 'name="weight_g"');
    has($page, 'name="temp_c"');
    lacks($page, 'name="complaint"', 'step 1 holds one subject only: no complaint field here');
    has($page, 'التالي');

    // reception cannot open the examination at all
    $rec = us_login('recep1', 'Recep-pass-12345');
    eq($rec->get('/visits/' . $id . '/wizard/1')->status, 403, 'reception is refused');
});

test('visits: خطوة من غير حقولها المطلوبة مش بتعدّي، والرسالة بتسمّي الحقل', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_start($admin, $appt);

    // step 1 has no required field: it moves on
    eq(vs_step($admin, $id, 1, ['weight_g' => '4200'])->status, 303, 'step 1 moves on');

    // step 2 without the complaint: stays on step 2 and names the field
    $res = vs_step($admin, $id, 2, ['complaint' => '', 'exam' => 'حرارة عالية']);
    eq($res->status, 303);
    has((string)($res->headers['Location'] ?? ''), '/wizard/2', 'it did not move past step 2');
    $page = $admin->get('/visits/' . $id . '/wizard/2')->body;
    has($page, 'الشكوى مطلوبة', 'the error names the complaint field');

    // with the complaint it moves on
    eq((string)(vs_step($admin, $id, 2, ['complaint' => 'بياكل أقل', 'exam' => '']) ->headers['Location'] ?? ''),
        '/visits/' . $id . '/wizard/3', 'step 2 saves and moves to step 3');

    // step 3 needs the diagnosis
    $res = vs_step($admin, $id, 3, ['diagnosis' => '']);
    has((string)($res->headers['Location'] ?? ''), '/wizard/3', 'no diagnosis: stays');
    has($admin->get('/visits/' . $id . '/wizard/3')->body, 'التشخيص مطلوب', 'the error names the diagnosis');

    // a prescription row with a name but no dose is refused, and the error names the drug
    $res = vs_step($admin, $id, 4, ['meds' => [['name' => 'أموكسيسيلين', 'dose' => '']]]);
    has((string)($res->headers['Location'] ?? ''), '/wizard/4', 'no dose: stays on the prescription step');
    has($admin->get('/visits/' . $id . '/wizard/4')->body, 'جرعة الدواء «أموكسيسيلين» مطلوبة', 'the error names the drug');
});

test('visits: المسودة بتتحفظ بين الخطوات، والحفظ التلقائي بيحفظ من غير انتقال', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_start($admin, $appt);
    vs_step($admin, $id, 1, ['weight_g' => '4200', 'temp_c' => '39.2']);

    // refresh of step 1 shows what was saved, not an empty form
    $page = $admin->get('/visits/' . $id . '/wizard/1')->body;
    has($page, 'value="4200"', 'the weight came back after the step was saved');
    has($page, 'value="39.2"', 'and the temperature');

    // autosave: same step, no move
    $t = $admin->token('/visits/' . $id . '/wizard/2');
    $res = $admin->post('/visits/' . $id . '/wizard/2/autosave', [
        '_csrf' => $t, 'complaint' => 'بياكل أقل من يومين', 'exam' => 'حرارة عالية',
    ]);
    eq($res->status, 200, 'autosave answers with json, not a redirect');
    ok(str_contains($res->body, '"saved":true'), 'and says it saved');
    $row = TestEnv::$db->all('SELECT symptoms_enc, status FROM visits WHERE id = ?', [$id])[0];
    ok(str_starts_with((string)$row['symptoms_enc'], 'v1:'), 'the complaint is sealed in the database');
    eq((string)$row['status'], 'open', 'the visit is still open after autosave');
    has($admin->get('/visits/' . $id . '/wizard/2')->body, 'بياكل أقل من يومين', 'the autosaved text is back on the step');
});

test('visits: النص الطبي مشفّر، وكل طبيب بياخد فحوصاته هو بس', function () {
    us_reset();
    vs_reset();
    $vet2 = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'vet2'", [cl_cid()]);
    if ($vet2 === 0) {
        TestEnv::user('vet2', 'veterinarian', 'د. سامي', 'Vet-pass-12345');
    }
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_complete($admin, $appt);

    $row = TestEnv::$db->all('SELECT * FROM visits WHERE id = ?', [$id])[0];
    ok(str_starts_with((string)$row['diagnosis_enc'], 'v1:'), 'the diagnosis is sealed');
    ok(!str_contains((string)$row['diagnosis_enc'], 'التهاب'), 'the plain diagnosis is nowhere in the column');
    eq((int)$row['weight_g'], 4200, 'the weight is stored');
    eq((string)$row['temp_c'], '39.2', 'the temperature is stored');
    eq((string)$row['status'], 'closed', 'the last step closes the visit');

    has($admin->get('/visits/' . $id)->body, 'التهاب معوي بسيط', 'admin reads the clinical text');

    // another doctor: the examination is not his, so the page does not exist for him
    $other = us_login('vet2', 'Vet-pass-12345');
    eq($other->get('/visits/' . $id)->status, 404, 'another doctor cannot open it');
    eq($other->get('/visits/' . $id . '/wizard/1')->status, 404, 'nor its wizard');
    eq($other->get('/visits/' . $id . '/prescription')->status, 404, 'nor the prescription');

    // reception sees the visit exists and its basic data, and nothing clinical
    $rec = us_login('recep1', 'Recep-pass-12345');
    $seen = $rec->get('/visits/' . $id);
    eq($seen->status, 200, 'reception may open the visit page');
    has($seen->body, 'بسبوسة');
    lacks($seen->body, 'التهاب معوي', 'but not the diagnosis');
    lacks($seen->body, 'أموكسيسيلين', 'and not the prescription');
});

test('visits: الإغلاق مش حذف، والفحص المقفول مش بيتعدل، والإضافة بتتسجل باسم كاتبها', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_complete($admin, $appt);
    $sealed = (string)TestEnv::$db->value('SELECT diagnosis_enc FROM visits WHERE id = ?', [$id]);

    // the wizard refuses a closed visit
    $res = $admin->get('/visits/' . $id . '/wizard/1');
    eq($res->status, 303, 'the wizard sends a closed visit back to its page');

    // the text is untouched
    eq((string)TestEnv::$db->value('SELECT diagnosis_enc FROM visits WHERE id = ?', [$id]), $sealed,
        'the sealed diagnosis is untouched after closing');

    // an addendum is appended, and the original stays as it is
    $t = $admin->token('/visits/' . $id);
    eq($admin->post('/visits/' . $id . '/addenda', ['_csrf' => $t, 'note' => 'الحيوان اتحسن بعد يومين'])->status, 303);
    $add = TestEnv::$db->all('SELECT note_enc, created_by FROM visit_addenda WHERE visit_id = ?', [$id]);
    eq(count($add), 1, 'the addendum is stored');
    ok(str_starts_with((string)$add[0]['note_enc'], 'v1:'), 'and sealed like the rest of the clinical text');
    eq((string)TestEnv::$db->value('SELECT diagnosis_enc FROM visits WHERE id = ?', [$id]), $sealed, 'the original is unchanged');
    has($admin->get('/visits/' . $id)->body, 'الحيوان اتحسن بعد يومين', 'the addendum shows on the page');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits WHERE id = ?', [$id]), 1, 'the visit is still there, not deleted');
});

test('visits: موعد واحد = فحص واحد، والرجوع للموعد بيفتح نفس المسودة', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_start($admin, $appt);
    eq(vs_start($admin, $appt), $id, 'the same appointment opens the same draft, not a second one');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits'), 1, 'still one visit');

    // an appointment with no animal cannot start a visit
    $appt2 = (int)TestEnv::$db->insert('appointments', [
        'clinic_id' => cl_cid(), 'owner_id' => $o, 'patient_id' => null,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), '13:00'),
        'duration_min' => 15, 'reason' => 'استشارة سريعة', 'status' => 'booked',
    ]);
    eq($admin->get('/visits/new?appointment_id=' . $appt2)->status, 303, 'it goes back to the appointments');
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM visits'), 1, 'and writes nothing');
});

test('visits: إغلاق الفحص بيحوّل الموعد لـ «خلص»', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_start($admin, $appt);
    eq((string)TestEnv::$db->value('SELECT status FROM appointments WHERE id = ?', [$appt]), 'arrived',
        'starting the examination marks the appointment as arrived');
    vs_step($admin, $id, 1, []);
    vs_step($admin, $id, 2, ['complaint' => 'بياكل أقل']);
    vs_step($admin, $id, 3, ['diagnosis' => 'نزلة معوية']);
    vs_step($admin, $id, 4, []);
    vs_step($admin, $id, 5, []);
    vs_step($admin, $id, 6, []);
    vs_step($admin, $id, 7, ['follow_up_on' => '']);
    eq((string)TestEnv::$db->value('SELECT status FROM appointments WHERE id = ?', [$appt]), 'done',
        'finishing the examination marks the appointment as done');
});
