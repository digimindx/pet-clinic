<?php
declare(strict_types=1);

/**
 * وحدة الفحوصات الكاملة: العلامات الحيوية، حقول النوع، الوصفة كصفوف مع حقن العيادة،
 * التحصين من الفحص، تاريخ المتابعة كموعد حقيقي، الروشتة A5، وصلاحيات المرفقات.
 */

test('examinations: العلامات الحيوية وحقول النوع والوصفة بتتحفظ وبتظهر في صفحة الفحص', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $bird = cl_patient($o, 'كوكتيل', 'bird');
    $appt = vs_appointment($o, $bird);

    $admin = cl_login();
    $id = vs_start($admin, $appt);
    vs_step($admin, $id, 1, ['weight_g' => '95', 'temp_c' => '41.5', 'heart_rate' => '300',
        'resp_rate' => '60', 'mucous' => 'وردي', 'crt' => 'أقل من ثانيتين', 'hydration' => 'طبيعي',
        'bcs' => '4', 'pain' => '2']);
    vs_step($admin, $id, 2, ['complaint' => 'قافل ريشه', 'exam' => 'ريش تالف على الصدر',
        'extras' => ['feathers' => 'تالف', 'resp_sound' => 'صفير', 'crop' => 'فاضية'], 'systems' => []]);
    vs_step($admin, $id, 3, ['diagnosis' => 'التهاب تنفسي', 'treatment' => 'مضاد حيوي']);
    vs_step($admin, $id, 4, ['meds' => [
        ['name' => 'دوكسي سيكلين', 'dose' => '0.1 مل', 'route' => 'PO', 'freq' => 'كل 24 ساعة', 'days' => '7', 'qty' => '7'],
        ['name' => 'فيتامين AD3E', 'dose' => '0.05 مل', 'route' => 'IM', 'freq' => 'مرة', 'days' => '1', 'qty' => '1', 'injected' => '1'],
    ]]);
    vs_step($admin, $id, 5, ['vaccine_name' => 'جدري الطيور', 'vaccine_given_on' => ap_today(),
        'vaccine_next_due_on' => ap_today(365)]);
    vs_step($admin, $id, 6, []);
    vs_step($admin, $id, 7, ['follow_up_on' => '']);

    $row = TestEnv::$db->all('SELECT * FROM visits WHERE id = ?', [$id])[0];
    eq((string)$row['temp_c'], '41.5', 'the temperature is stored');
    eq((int)$row['heart_rate'], 300, 'the heart rate is stored');
    eq((int)$row['bcs'], 4, 'the BCS is stored');
    eq((string)$row['mucous'], 'وردي', 'the mucous membranes are stored');
    ok(str_starts_with((string)$row['extras_enc'], 'v1:'), 'the species fields are sealed like the rest of the clinical text');

    $meds = TestEnv::$db->all('SELECT * FROM visit_medications WHERE visit_id = ? ORDER BY sort_order', [$id]);
    eq(count($meds), 2, 'both drugs are stored as rows');
    eq((string)$meds[0]['drug_name'], 'دوكسي سيكلين');
    eq((string)$meds[0]['dose'], '0.1 مل');
    eq((string)$meds[0]['route'], 'PO');
    eq((int)$meds[0]['injected_in_clinic'], 0, 'the oral drug is not marked as injected');
    eq((int)$meds[1]['injected_in_clinic'], 1, 'the injected drug is marked');

    // the vaccination recorded in the examination points at the visit
    $vac = TestEnv::$db->all('SELECT * FROM vaccinations WHERE visit_id = ?', [$id]);
    eq(count($vac), 1, 'the vaccination from the examination is stored');
    eq((string)$vac[0]['vaccine_name'], 'جدري الطيور');
    eq((string)$vac[0]['next_due_on'], ap_today(365), 'with its next due date');

    $page = $admin->get('/visits/' . $id)->body;
    has($page, '41.5', 'the temperature shows on the visit page');
    has($page, 'دوكسي سيكلين', 'and the prescription');
    has($page, 'تم الحقن في العيادة', 'the injected drug is marked in the prescription table');
    has($page, 'حالة الريش', 'the species fields are labelled');
    has($page, 'تالف', 'and their values are there');
    has($page, 'جدري الطيور', 'the vaccination is listed');
});

test('examinations: الروشتة A5 فيها هوية العيادة والطبيب والتشخيص والأدوية والحقن والمتابعة', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p);

    $admin = cl_login();
    $id = vs_start($admin, $appt);
    vs_step($admin, $id, 1, ['weight_g' => '4200']);
    vs_step($admin, $id, 2, ['complaint' => 'بياكل أقل']);
    vs_step($admin, $id, 3, ['diagnosis' => 'التهاب معوي بسيط']);
    vs_step($admin, $id, 4, ['meds' => [
        ['name' => 'أموكسيسيلين', 'dose' => '0.5 مل', 'route' => 'PO'],
        ['name' => 'محلول جفاف', 'dose' => '50 مل', 'route' => 'SC', 'injected' => '1'],
    ]]);
    vs_step($admin, $id, 5, []);
    vs_step($admin, $id, 6, []);
    vs_step($admin, $id, 7, ['follow_up_on' => ap_today(5)]);

    $res = $admin->get('/visits/' . $id . '/prescription');
    eq($res->status, 200, 'the prescription page opens');
    has($res->body, 'عيادة الأمل', 'the clinic identity is at the top');
    has($res->body, 'د. أحمد مبروك', 'the responsible doctor is named');
    has($res->body, 'سلمى فؤاد', 'the client');
    has($res->body, 'بسبوسة', 'the animal');
    has($res->body, 'تشخيص الحالة', 'the diagnosis box');
    has($res->body, 'التهاب معوي بسيط', 'with the diagnosis in it');
    has($res->body, 'اسم الدواء', 'the drugs table');
    has($res->body, 'أموكسيسيلين');
    has($res->body, '0.5 مل', 'the dose column');
    has($res->body, 'وصف', 'the note column appears when something was injected');
    has($res->body, 'تم الحقن في العيادة');
    has($res->body, 'المتابعة', 'the follow-up date is at the end');
    has($res->body, 'assets/prescription.css', 'the prescription has its own stylesheet, not the app theme');
    lacks($res->body, 'class="side"', 'no navigation on the printed page');
});

test('examinations: تاريخ المتابعة بيتحول لموعد حقيقي في التقويم', function () {
    vs_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $appt = vs_appointment($o, $p, '09:30');

    $admin = cl_login();
    $id = vs_start($admin, $appt);
    vs_step($admin, $id, 1, []);
    vs_step($admin, $id, 2, ['complaint' => 'بياكل أقل']);
    vs_step($admin, $id, 3, ['diagnosis' => 'التهاب معوي']);
    vs_step($admin, $id, 4, []);
    vs_step($admin, $id, 5, []);
    vs_step($admin, $id, 6, []);
    vs_step($admin, $id, 7, ['follow_up_on' => ap_today(3)]);

    $followUpId = (int)TestEnv::$db->value('SELECT follow_up_appointment_id FROM visits WHERE id = ?', [$id]);
    ok($followUpId > 0, 'the visit remembers the appointment it created');
    $followUp = TestEnv::$db->all('SELECT * FROM appointments WHERE id = ?', [$followUpId])[0];
    eq((string)$followUp['reason'], 'متابعة فحص');
    eq((string)$followUp['status'], 'booked', 'it is a normal booked appointment');
    eq((int)$followUp['patient_id'], $p, 'for the same animal');
    eq((int)$followUp['owner_id'], $o, 'and the same client');
    eq((new DateTimeImmutable((string)$followUp['starts_at'], new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d'), ap_today(3), 'on the chosen clinic day');
    eq((new DateTimeImmutable((string)$followUp['starts_at'], new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Africa/Cairo'))->format('H:i'), '09:30',
        'at the same time of day as the visit');

    // and it shows on the appointments screen for that day
    $day = ap_today(3);
    has($admin->get('/appointments?date=' . $day)->body, 'بسبوسة', 'the follow-up appointment is on the day list');
});

test('examinations: مرفقات الفحص محمية — طبيب تاني مش بياخدها، والأدمن بس اللي بيقرا الكل', function () {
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
    $id = vs_start($admin, $appt);

    // a stored attachment row (the upload itself needs a real multipart body, which the kernel test client does not send)
    $att = (int)TestEnv::$db->insert('visit_attachments', [
        'clinic_id' => cl_cid(), 'visit_id' => $id, 'kind' => 'xray', 'filename' => 'xray.png',
        'mime' => 'image/png', 'byte_size' => 1024, 'sha256' => str_repeat('a', 64),
        'storage_key' => 'attachments/test/xray.enc', 'created_by' => cl_admin_id(),
    ]);

    $other = us_login('vet2', 'Vet-pass-12345');
    eq($other->get('/visits/' . $id . '/attachments/' . $att)->status, 404, 'another doctor cannot download it');

    $rec = us_login('recep1', 'Recep-pass-12345');
    eq($rec->get('/visits/' . $id . '/attachments/' . $att)->status, 404, 'reception cannot download it');

    // the admin is not the owner doctor either, but visit.read_all lets him open it; the bytes are missing here
    $res = $admin->get('/visits/' . $id . '/attachments/' . $att);
    eq($res->status, 404, 'a missing file on disk is a 404, not an error page');

    // the step still lists the attachment for the owner
    has($admin->get('/visits/' . $id . '/wizard/6')->body, 'xray.png', 'the attachment is listed on its step');
    eq($admin->get('/visits/' . $id . '/attachments/99999')->status, 404, 'an unknown attachment is a 404');
});
