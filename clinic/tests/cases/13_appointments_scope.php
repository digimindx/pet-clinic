<?php
declare(strict_types=1);

/**
 * المواعيد: الطبيب يشوف مواعيده هو بس — القائمة، شريط الأسبوع، عدّاد اليوم، الرئيسية، والجرس.
 * الأدمن والمدير بيشوفوا كل العيادة. والمواعيد القديمة اللي متسجلة باسم مدير النظام بتتحوّل لطبيب حقيقي
 * من شاشة التعديل، ومش بتظهر في قائمة أي طبيب.
 */

function as_appt(int $vet, string $time, string $reason, int $owner, ?int $patient = null): int
{
    return (int)TestEnv::$db->insert('appointments', [
        'clinic_id' => cl_cid(), 'owner_id' => $owner, 'patient_id' => $patient,
        'vet_user_id' => $vet, 'starts_at' => ap_local(ap_today(), $time),
        'duration_min' => 30, 'reason' => $reason, 'status' => 'booked',
    ]);
}

function as_vet2(): int
{
    $id = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'vet2'", [cl_cid()]);
    return $id > 0 ? $id : TestEnv::user('vet2', 'veterinarian', 'د. سامي', 'Vet-pass-12345');
}

test('appointments: a doctor sees his own day only, while admin and manager see every doctor', function () {
    ap_reset();
    us_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $vet1 = ap_vet_id();
    $vet2 = as_vet2();
    $adminId = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'admin1'", [cl_cid()]);

    as_appt($vet1, '09:30', 'كشف دوري', $o, $p);
    as_appt($vet2, '10:30', 'متابعة جلدية', $o, $p);
    // موعد قديم متسجل باسم مدير النظام قبل ما فلتر الأطباء يتعمل
    as_appt($adminId, '11:30', 'استشارة قديمة', $o, $p);

    $day = '/appointments?date=' . ap_today();

    // الطبيب الأول: موعده هو بس
    $v1 = us_login('vet1', 'Vet-pass-12345');
    $page = $v1->get($day)->body;
    has($page, 'كشف دوري', 'his own appointment is there');
    lacks($page, 'متابعة جلدية', 'the other doctor appointment is not');
    lacks($page, 'استشارة قديمة', 'nor the legacy administrator row');

    // طبيب لسه مفيش له مواعيد: مفيش صفوف ولا عدّاد في الجرس
    $v2 = us_login('vet2', 'Vet-pass-12345');
    $page2 = $v2->get('/appointments?date=' . ap_today(3))->body;
    has($page2, 'مفيش مواعيد', 'an empty day for him');
    lacks($page2, 'استشارة قديمة', 'and no administrator rows anywhere in his day');

    // الأدمن: كل العيادة، ومنها صف مدير النظام القديم
    $admin = cl_login();
    $all = $admin->get($day)->body;
    has($all, 'كشف دوري', 'admin sees the first doctor');
    has($all, 'متابعة جلدية', 'and the second');
    has($all, 'استشارة قديمة', 'and the legacy administrator row');

    // المدير كمان بيشوف الكل
    $mid = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'mgr1'", [cl_cid()]);
    if ($mid === 0) {
        TestEnv::user('mgr1', 'manager', 'مدير العيادة', 'Manager-pass-12345');
    }
    $mgr = us_login('mgr1', 'Manager-pass-12345');
    has($mgr->get($day)->body, 'استشارة قديمة', 'the manager sees every doctor too');
});

test('appointments: the week strip and the dashboard count only the doctor own day', function () {
    ap_reset();
    us_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $vet1 = ap_vet_id();
    $vet2 = as_vet2();

    as_appt($vet1, '09:30', 'كشف دوري', $o, $p);
    as_appt($vet2, '10:30', 'متابعة جلدية', $o, $p);

    $v1 = us_login('vet1', 'Vet-pass-12345');
    $page = $v1->get('/appointments?date=' . ap_today())->body;
    // شريط الأسبوع بيعدّ مواعيد الطبيب هو: يوم فيه موعد واحد بيقول «موعد واحد»
    has($page, 'موعد واحد', 'the week strip counts his one appointment');
    lacks($page, 'موعدان', 'and not the two of the whole clinic');

    $admin = cl_login();
    has($admin->get('/appointments?date=' . ap_today())->body, 'موعدان', 'the admin strip counts both');

    // الرئيسية: كارت «مواعيد اليوم» بيعدّ اللي المستخدم بيشوفه بس
    $kpi = static function (string $html): string {
        return preg_match('/data-kpi="appointments">(\d+)</', $html, $m) === 1 ? $m[1] : '?';
    };
    eq('1', $kpi($v1->get('/')->body), 'the doctor dashboard counts his one appointment');
    eq('2', $kpi($admin->get('/')->body), 'the admin dashboard counts the whole clinic');
});

test('appointments: a doctor cannot touch another doctor appointment, and the admin reassigns a legacy row', function () {
    ap_reset();
    us_reset();
    $o = cl_owner('سلمى فؤاد', '01005556677');
    $p = cl_patient($o, 'بسبوسة');
    $vet1 = ap_vet_id();
    $vet2 = as_vet2();
    $adminId = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'admin1'", [cl_cid()]);

    $mine = as_appt($vet1, '09:30', 'كشف دوري', $o, $p);
    $theirs = as_appt($vet2, '10:30', 'متابعة جلدية', $o, $p);
    $legacy = as_appt($adminId, '11:30', 'استشارة قديمة', $o, $p);

    $v1 = us_login('vet1', 'Vet-pass-12345');
    eq($v1->get('/appointments/' . $theirs . '/edit')->status, 404, 'another doctor appointment edit is 404');
    $t = $v1->token('/clients');
    eq($v1->post('/appointments/' . $theirs . '/status', ['_csrf' => $t, 'status' => 'done'])->status, 404, 'and so is its status');
    eq($v1->get('/appointments/' . $legacy . '/edit')->status, 404, 'the legacy administrator row is not his either');
    eq($v1->get('/appointments/' . $mine . '/edit')->status, 200, 'his own appointment opens');

    // الأدمن بيحوّل الصف القديم لطبيب حقيقي
    $admin = cl_login();
    $t = $admin->token('/appointments/' . $legacy . '/edit');
    eq($admin->post('/appointments/' . $legacy, [
        '_csrf' => $t, 'vet_user_id' => (string)$vet2, 'date' => ap_today(),
        'time_h' => '11', 'time_m' => '30', 'time_ap' => 'am', 'duration_min' => '30',
        'reason' => 'استشارة قديمة',
    ])->status, 303, 'the admin saves the reassignment');
    eq((int)TestEnv::$db->value('SELECT vet_user_id FROM appointments WHERE id = ?', [$legacy]), $vet2, 'the row belongs to a real doctor now');
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'appointment.updated' AND entity_id = ?", [$legacy]), 1, 'and it is audited');

    $v2 = us_login('vet2', 'Vet-pass-12345');
    has($v2->get('/appointments?date=' . ap_today())->body, 'استشارة قديمة', 'the new doctor sees it in his day');
    lacks($v1->get('/appointments?date=' . ap_today())->body, 'استشارة قديمة', 'and the other doctor still does not');

    // موعد مش موجود = 404
    eq($admin->get('/appointments/999999/edit')->status, 404, 'a missing appointment is 404');
});
