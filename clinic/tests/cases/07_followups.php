<?php
declare(strict_types=1);

use Clinic\Core\Clock;
use Clinic\Core\Db;

/**
 * متابعة التطعيمات (the due list and the call log) and the clients CSV export.
 * The due list is relative to today in the clinic timezone, so every fixture is built from today's date.
 */

function fu_reset(): void
{
    foreach (['visit_systems', 'visits', 'appointments', 'vaccination_followups', 'vaccinations', 'patients', 'owners'] as $t) {
        TestEnv::$db->run('DELETE FROM ' . $t);
    }
}

function fu_day(int $offset): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo')))
        ->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
}

function fu_vacc(int $patientId, string $vaccine, int $givenOffset, ?int $dueOffset): int
{
    return TestEnv::$db->insert('vaccinations', [
        'clinic_id' => cl_cid(),
        'patient_id' => $patientId,
        'vaccine_name' => $vaccine,
        'given_on' => fu_day($givenOffset),
        'next_due_on' => $dueOffset === null ? null : fu_day($dueOffset),
        'created_by' => cl_admin_id(),
    ]);
}

// ---------------------------------------------------------------------------------------------

test('follow-ups: due in 3 days and 12 days late are listed, due in 30 days is not', function () {
    fu_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    $simba = cl_patient($o, 'سيمبا', 'cat');
    $rex = cl_patient($o, 'ريكس');
    fu_vacc($luna, 'التطعيم الرباعي', -362, 3);
    fu_vacc($simba, 'التطعيم الثلاثي', -412, -12);
    fu_vacc($rex, 'السعار', -30, 30);

    $c = cl_login();
    $r = $c->get('/follow-ups/vaccinations');
    eq($r->status, 200);
    has($r->body, 'لونا');
    has($r->body, 'سيمبا');
    lacks($r->body, 'ريكس');
    has($r->body, '01001234567');
    has($r->body, 'متأخر 12 يوم');
    has($r->body, 'خلال 3 أيام');
    eq($c->get('/follow-ups/vaccinations?filter=overdue')->body === '', false);
    $overdue = $c->get('/follow-ups/vaccinations?filter=overdue')->body;
    has($overdue, 'سيمبا');
    lacks($overdue, 'لونا');
    $soon = $c->get('/follow-ups/vaccinations?filter=soon')->body;
    has($soon, 'لونا');
    lacks($soon, 'سيمبا');
});

test('follow-ups: a newer dose, a deceased animal and a missing due date are not chased', function () {
    fu_reset();
    $o = cl_owner('أحمد فتحي', '01009998887');
    $luna = cl_patient($o, 'لونا');
    fu_vacc($luna, 'التطعيم الرباعي', -400, -30);   // old dose, already chased
    fu_vacc($luna, 'التطعيم الرباعي', -5, 360);     // the newer dose wins: nothing due
    $dead = cl_patient($o, 'بيلو');
    fu_vacc($dead, 'السعار', -380, -10);
    TestEnv::$db->update('patients', ['deceased_on' => fu_day(-20)], ['id' => $dead, 'clinic_id' => cl_cid()]);
    $nodue = cl_patient($o, 'مشكا');
    fu_vacc($nodue, 'السعار', -30, null);

    $page = cl_login()->get('/follow-ups/vaccinations')->body;
    lacks($page, 'لونا');
    lacks($page, 'بيلو');
    lacks($page, 'مشكا');
    has($page, 'مفيش حيوانات مستحقة');
});

test('follow-ups: recording a call stores who called, when and the outcome, and shows on the list', function () {
    fu_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    fu_vacc($luna, 'التطعيم الرباعي', -362, 3);

    $c = cl_login();
    $t = $c->token('/follow-ups/vaccinations');
    $r = $c->post('/follow-ups/vaccinations/contact', [
        '_csrf' => $t,
        'patient_id' => (string)$luna,
        'vaccine' => 'التطعيم الرباعي',
        'outcome' => 'booked',
        'note' => 'هيجي السبت الصبح',
    ]);
    eq($r->status, 303);
    $row = TestEnv::$db->one('SELECT * FROM vaccination_followups WHERE clinic_id = ? ORDER BY id DESC LIMIT 1', [cl_cid()]);
    ok($row !== null, 'a call row exists');
    eq((int)$row['contacted_by'], cl_admin_id());
    eq((string)$row['outcome'], 'booked');
    eq((string)$row['note'], 'هيجي السبت الصبح');
    eq((string)$row['due_on'], fu_day(3));
    eq((int)$row['patient_id'], $luna);
    ok((string)$row['contacted_at'] !== '', 'contacted_at is stamped');
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'vaccination.contacted' AND entity = 'vaccination_followup'"), 1);

    $page = $c->get('/follow-ups/vaccinations')->body;
    has($page, 'تم الحجز');
    has($page, 'هيجي السبت الصبح');
    has($page, 'د. أحمد مبروك');
    lacks($c->get('/follow-ups/vaccinations?filter=pending')->body, 'لونا');
    has($c->get('/follow-ups/vaccinations?filter=contacted')->body, 'لونا');

    // a second call is a second row, and the list shows the newest one
    $t2 = $c->token('/follow-ups/vaccinations');
    $c->post('/follow-ups/vaccinations/contact', [
        '_csrf' => $t2, 'patient_id' => (string)$luna, 'vaccine' => 'التطعيم الرباعي', 'outcome' => 'no_answer', 'note' => '',
    ]);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM vaccination_followups WHERE clinic_id = ?', [cl_cid()]), 2);
    has($c->get('/follow-ups/vaccinations')->body, 'مردش');
});

test('follow-ups: a vaccine that is not due cannot be logged, and reception cannot log at all', function () {
    fu_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    fu_vacc($luna, 'التطعيم الرباعي', -362, 3);

    $recep = cl_login('recep1', 'Recep-pass-12345');
    eq($recep->get('/follow-ups/vaccinations')->status, 200);
    has($recep->get('/follow-ups/vaccinations')->body, 'لونا');
    lacks($recep->get('/follow-ups/vaccinations')->body, 'name="outcome"');
    $t = $recep->token('/follow-ups/vaccinations');
    eq($recep->post('/follow-ups/vaccinations/contact', [
        '_csrf' => $t, 'patient_id' => (string)$luna, 'vaccine' => 'التطعيم الرباعي', 'outcome' => 'booked',
    ])->status, 403);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM vaccination_followups'), 0);

    $c = cl_login();
    $t2 = $c->token('/follow-ups/vaccinations');
    $c->post('/follow-ups/vaccinations/contact', [
        '_csrf' => $t2, 'patient_id' => (string)$luna, 'vaccine' => 'تطعيم مش موجود', 'outcome' => 'booked',
    ]);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM vaccination_followups'), 0);

    $ro = cl_login('ro1', 'Readonly-pass-123');
    eq($ro->get('/follow-ups/vaccinations')->status, 200);
    lacks($ro->get('/follow-ups/vaccinations')->body, 'name="outcome"');
    $t3 = $ro->token('/follow-ups/vaccinations');
    eq($ro->post('/follow-ups/vaccinations/contact', [
        '_csrf' => $t3, 'patient_id' => (string)$luna, 'vaccine' => 'التطعيم الرباعي', 'outcome' => 'refused',
    ])->status, 403);
    eq($ro->get('/settings')->status, 403);
});

test('follow-ups: the window comes from settings, and the manager role cannot open settings', function () {
    fu_reset();
    $o = cl_owner('أحمد فتحي', '01009998887');
    $rex = cl_patient($o, 'ريكس');
    fu_vacc($rex, 'السعار', -30, 20);

    $c = cl_login();
    lacks($c->get('/follow-ups/vaccinations')->body, 'ريكس');
    has($c->get('/settings')->body, 'نافذة المتابعة');
    $t = $c->token('/settings');
    $r = $c->post('/settings', ['_csrf' => $t, 'vaccination_due_days' => '30']);
    eq($r->status, 303);
    eq((string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'vaccination_due_days'", [cl_cid()]), '30');
    has($c->get('/follow-ups/vaccinations')->body, 'ريكس');
    has($c->get('/follow-ups/vaccinations')->body, '30 يوم');
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'settings.updated'"), 1);

    // out of range: refused, the old value stays
    $t2 = $c->token('/settings');
    $c->post('/settings', ['_csrf' => $t2, 'vaccination_due_days' => '500']);
    eq((string)TestEnv::$db->value("SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = 'vaccination_due_days'", [cl_cid()]), '30');

    TestEnv::user('mgr_fu', 'manager', 'مدير العيادة', 'Mgr-pass-123456');
    $mgr = cl_login('mgr_fu', 'Mgr-pass-123456');
    eq($mgr->get('/settings')->status, 403);
    eq($mgr->get('/follow-ups/vaccinations')->status, 200);
});

test('clients: the CSV export follows the filter and the search, and is audited', function () {
    fu_reset();
    $active = cl_owner('أحمد فتحي', '01001112223');
    $gone = cl_owner('منى سعيد', '01004445556');
    TestEnv::$db->update('owners', ['status' => 'inactive'], ['id' => $gone, 'clinic_id' => cl_cid()]);

    $c = cl_login();
    $r = $c->get('/clients/export?status=inactive');
    eq($r->status, 200);
    has((string)($r->headers['Content-Type'] ?? ''), 'text/csv');
    has((string)($r->headers['Content-Disposition'] ?? ''), 'attachment; filename="clients-inactive-');
    ok(str_starts_with($r->body, "\xEF\xBB\xBF"), 'starts with a UTF-8 BOM for Excel');
    has($r->body, 'منى سعيد');
    has($r->body, 'غير نشط');
    lacks($r->body, 'أحمد فتحي');

    $all = $c->get('/clients/export')->body;
    has($all, 'أحمد فتحي');
    has($all, 'منى سعيد');
    has($all, 'العميل,الموبايل');

    $search = $c->get('/clients/export?q=' . rawurlencode('منى') . '&status=all')->body;
    has($search, 'منى سعيد');
    lacks($search, 'أحمد فتحي');

    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'owner.exported'"), 3);
    eq($c->get('/clients/export')->status, 200);
    eq(cl_login('ro1', 'Readonly-pass-123')->get('/clients/export')->status, 200);
});
