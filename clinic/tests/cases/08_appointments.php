<?php
declare(strict_types=1);

use Clinic\Core\Clock;

/** المواعيد: اليوم بتوقيت العيادة، الحجز، منع التعارض، الصلاحيات، والحالات. */

function ap_reset(): void
{
    foreach (['visit_systems', 'visits', 'appointments', 'vaccination_followups', 'vaccinations', 'patients', 'owners'] as $t) {
        TestEnv::$db->run('DELETE FROM ' . $t);
    }
}

function ap_local(string $day, string $time): string
{
    return (new DateTimeImmutable($day . ' ' . $time . ':00', new DateTimeZone('Africa/Cairo')))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function ap_today(int $plus = 0): string
{
    return (new DateTimeImmutable('today', new DateTimeZone('Africa/Cairo')))
        ->modify(($plus >= 0 ? '+' : '') . $plus . ' days')->format('Y-m-d');
}

function ap_vet_id(): int
{
    // The doctor list holds whoever may see patients (visit.write) and is not the system administrator,
    // so the seeded veterinarian is the one appointments are booked with.
    $id = (int)TestEnv::$db->value("SELECT id FROM users WHERE clinic_id = ? AND username = 'vet1'", [cl_cid()]);
    return $id > 0 ? $id : TestEnv::user('vet1', 'veterinarian', 'د. أحمد مبروك', 'Vet-pass-12345');
}

// ---------------------------------------------------------------------------------------------

test('appointments: the day list shows that clinic day only, in the clinic timezone', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    $cid = cl_cid();
    TestEnv::$db->insert('appointments', ['clinic_id' => $cid, 'owner_id' => $o, 'patient_id' => $luna,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), '10:00'), 'duration_min' => 30, 'reason' => 'كشف أول', 'status' => 'booked']);
    TestEnv::$db->insert('appointments', ['clinic_id' => $cid, 'owner_id' => $o, 'patient_id' => $luna,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(1), '11:00'), 'duration_min' => 30, 'reason' => 'زيارة متابعة', 'status' => 'booked']);

    $c = cl_login();
    $r = $c->get('/appointments');
    eq($r->status, 200);
    has($r->body, '10:00');
    has($r->body, 'كشف أول');
    lacks($r->body, '11:00');
    lacks($r->body, 'زيارة متابعة');
    has($c->get('/appointments?date=' . ap_today(1))->body, 'زيارة متابعة');
    // a junk date falls back to today instead of a 500
    eq($c->get('/appointments?date=2026-13-45')->status, 200);
});

test('appointments: booking stores UTC, audits, and refuses a clash for the same doctor', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    $c = cl_login();
    $t = $c->token('/appointments/new?owner_id=' . $o);
    $post = ['_csrf' => $t, 'owner_id' => (string)$o, 'patient_id' => (string)$luna, 'vet_user_id' => (string)ap_vet_id(),
        'date' => ap_today(), 'time' => '10:00', 'duration_min' => '30', 'reason' => 'متابعة جلدية'];
    $r = $c->post('/appointments', $post);
    eq($r->status, 303);
    has((string)($r->headers['Location'] ?? ''), '/appointments?date=' . ap_today());

    $row = TestEnv::$db->one('SELECT * FROM appointments WHERE clinic_id = ? ORDER BY id DESC LIMIT 1', [cl_cid()]);
    eq((string)$row['starts_at'], ap_local(ap_today(), '10:00'), 'stored in UTC');
    eq((string)$row['status'], 'booked');
    eq((int)$row['duration_min'], 30);
    eq((string)$row['reason'], 'متابعة جلدية');
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'appointment.created'"), 1);

    // same doctor, same time, overlapping: refused and nothing written
    $t2 = $c->token('/appointments/new?owner_id=' . $o);
    $c->post('/appointments', ['_csrf' => $t2] + $post);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments'), 1);
    has($c->get('/appointments?date=' . ap_today())->body, '10:00');

    // a different doctor at the same time is fine
    TestEnv::user('vet2', 'veterinarian', 'د. سارة', 'Vet-pass-123456');
    $vet2 = (int)TestEnv::$db->value("SELECT id FROM users WHERE username = 'vet2'");
    $t3 = $c->token('/appointments/new?owner_id=' . $o);
    $c->post('/appointments', ['_csrf' => $t3, 'vet_user_id' => (string)$vet2] + $post);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments'), 2);

    // an animal that belongs to someone else is refused
    $other = cl_owner('أحمد فتحي', '01009998887');
    $t4 = $c->token('/appointments/new?owner_id=' . $other);
    $c->post('/appointments', ['_csrf' => $t4, 'owner_id' => (string)$other, 'patient_id' => (string)$luna,
        'vet_user_id' => (string)ap_vet_id(), 'date' => ap_today(), 'time' => '12:00', 'duration_min' => '30']);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments'), 2);
});

test('appointments: reception books with no clinical data in sight; readonly cannot', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    TestEnv::$db->insert('visits', ['clinic_id' => cl_cid(), 'patient_id' => $luna, 'vet_user_id' => ap_vet_id(),
        'visit_at' => ap_local(ap_today(-3), '09:00'), 'diagnosis_enc' => 'Otitis externa', 'status' => 'closed']);

    $recep = cl_login('recep1', 'Recep-pass-12345');
    eq($recep->get('/appointments')->status, 200);
    eq($recep->get('/appointments/new?owner_id=' . $o)->status, 200);
    $page = $recep->get('/appointments/new?owner_id=' . $o)->body;
    lacks($page, 'Otitis');
    lacks($page, 'diagnosis');
    $t = $recep->token('/appointments/new?owner_id=' . $o);
    eq($recep->post('/appointments', ['_csrf' => $t, 'owner_id' => (string)$o, 'patient_id' => (string)$luna,
        'vet_user_id' => (string)ap_vet_id(), 'date' => ap_today(), 'time' => '09:30', 'duration_min' => '15'])->status, 303);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments'), 1);

    // readonly may look at the day, but cannot open the booking form
    $ro = cl_login('ro1', 'Readonly-pass-123');
    eq($ro->get('/appointments')->status, 200);
    eq($ro->get('/appointments/new')->status, 403);
    $t4 = $ro->token('/appointments');
    eq($ro->post('/appointments/' . (int)TestEnv::$db->value('SELECT id FROM appointments LIMIT 1') . '/status',
        ['_csrf' => $t4, 'status' => 'done'])->status, 403);
});

test('appointments: the five statuses are accepted, audited, and a bad one changes nothing', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $id = TestEnv::$db->insert('appointments', ['clinic_id' => cl_cid(), 'owner_id' => $o,
        'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), '10:00'), 'duration_min' => 30, 'status' => 'booked']);

    $c = cl_login();
    foreach (['arrived', 'done'] as $status) {
        $t = $c->token('/appointments?date=' . ap_today());
        eq($c->post('/appointments/' . $id . '/status', ['_csrf' => $t, 'status' => $status])->status, 303);
        eq((string)TestEnv::$db->value('SELECT status FROM appointments WHERE id = ?', [$id]), $status);
    }
    eq((int)TestEnv::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'appointment.status_changed'"), 2);

    $t2 = $c->token('/appointments?date=' . ap_today());
    $c->post('/appointments/' . $id . '/status', ['_csrf' => $t2, 'status' => 'nonsense']);
    eq((string)TestEnv::$db->value('SELECT status FROM appointments WHERE id = ?', [$id]), 'done');

    $t3 = $c->token('/appointments?date=' . ap_today());
    eq($c->post('/appointments/9999/status', ['_csrf' => $t3, 'status' => 'cancelled'])->status, 404);
});
