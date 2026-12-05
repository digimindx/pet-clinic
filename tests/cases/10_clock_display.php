<?php
declare(strict_types=1);

/**
 * الساعة على الشاشة: 12 ساعة مع ص/م، والفترة مكتوبة كلام عربي عشان RTL ما يقراهاش بالعكس.
 * التخزين زي ما هو UTC — ده عرض بس.
 */

test('clock: appointment ranges read as Arabic words with ص/م, never a bare HH:MM – HH:MM', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    $cid = cl_cid();
    foreach ([['09:30', 30], ['14:15', 30], ['12:00', 60], ['00:30', 15]] as [$time, $min]) {
        TestEnv::$db->insert('appointments', ['clinic_id' => $cid, 'owner_id' => $o, 'patient_id' => $luna,
            'vet_user_id' => ap_vet_id(), 'starts_at' => ap_local(ap_today(), $time), 'duration_min' => $min,
            'reason' => 'كشف', 'status' => 'booked']);
    }

    $c = cl_login();
    $body = $c->get('/appointments')->body;

    has($body, 'من 9:30 ص إلى 10:00 ص');
    has($body, 'من 2:15 م إلى 2:45 م');
    has($body, 'من 12:00 م إلى 1:00 م', 'noon is 12 م, not 0');
    has($body, 'من 12:30 ص إلى 12:45 ص', 'half past midnight is 12:30 ص');
    lacks($body, '09:30', 'no bare 24-hour clock anywhere');
    lacks($body, '– 10:00', 'no dash range that RTL can read backwards');
    has($body, '4 مواعيد', 'the week strip counts in words, not a bare digit next to the day number');

    // the dashboard list says ص/م too
    $dash = $c->get('/')->body;
    has($dash, '9:30 ص');
    has($dash, '2:15 م');
    lacks($dash, '09:30');
});

test('clock: the booking form asks for ساعة/دقيقة/ص-م and stores the same instant in UTC', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    $vet = ap_vet_id();
    $c = cl_login();

    $page = $c->get('/appointments/new?owner_id=' . $o)->body;
    has($page, 'name="time_h"');
    has($page, 'name="time_m"');
    has($page, 'name="time_ap"');
    lacks($page, 'type="time"', 'no locale-dependent native time input');

    $base = ['owner_id' => (string)$o, 'patient_id' => (string)$luna, 'vet_user_id' => (string)$vet,
        'date' => ap_today(), 'duration_min' => '30'];

    // 2:15 م = 14:15 Cairo = 12:15 UTC
    $t = $c->token('/appointments/new?owner_id=' . $o);
    eq($c->post('/appointments', ['_csrf' => $t, 'time_h' => '2', 'time_m' => '15', 'time_ap' => 'pm'] + $base)->status, 303);
    eq((string)TestEnv::$db->value('SELECT starts_at FROM appointments ORDER BY id DESC LIMIT 1'),
        ap_local(ap_today(), '14:15'));

    // 12:00 ص = midnight
    $t = $c->token('/appointments/new?owner_id=' . $o);
    $c->post('/appointments', ['_csrf' => $t, 'time_h' => '12', 'time_m' => '0', 'time_ap' => 'am'] + $base);
    eq((string)TestEnv::$db->value('SELECT starts_at FROM appointments ORDER BY id DESC LIMIT 1'),
        ap_local(ap_today(), '00:00'));

    // a 13 o'clock hour is refused, and nothing is written
    $before = (int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments');
    $t = $c->token('/appointments/new?owner_id=' . $o);
    eq($c->post('/appointments', ['_csrf' => $t, 'time_h' => '13', 'time_m' => '0', 'time_ap' => 'am'] + $base)->status, 303);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments'), $before);

    // a hand-posted 24-hour time is still accepted
    $t = $c->token('/appointments/new?owner_id=' . $o);
    $c->post('/appointments', ['_csrf' => $t, 'time' => '11:30'] + $base);
    eq((string)TestEnv::$db->value('SELECT starts_at FROM appointments ORDER BY id DESC LIMIT 1'),
        ap_local(ap_today(), '11:30'));
});

test('clock: a timestamp that carries a date shows a readable time next to it', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($o, 'لونا');
    TestEnv::$db->insert('visits', ['clinic_id' => cl_cid(), 'patient_id' => $luna, 'vet_user_id' => ap_vet_id(),
        'visit_at' => '2026-05-01 09:05:00', 'diagnosis_enc' => 'Otitis externa', 'status' => 'closed']);

    $c = cl_login();
    $body = $c->get('/clients/' . $o)->body;
    // 09:05 UTC in May is 12:05 in Cairo (Egypt is on summer time then), and it must say م.
    has($body, '2026-05-01 · 12:05 م');
    lacks($body, '2026-05-01 11:05', 'no 24-hour date-time string on screen');
});

test('clock: the time row reads hour, separator, minute, ص/م left to right, so 9:00 ص looks like 9:00 ص', function () {
    ap_reset();
    $o = cl_owner('منى سعيد', '01001234567');
    cl_patient($o, 'لونا');
    $c = cl_login();
    $page = $c->get('/appointments/new?owner_id=' . $o)->body;

    // The row is an LTR island inside the RTL page. Without it the flex row lays out
    // right to left and the hour lands where the minutes should be read.
    has($page, 'class="clockrow" dir="ltr"');
    $h = strpos($page, 'id="time_h"');
    $sep = strpos($page, 'class="clocksep"');
    $m = strpos($page, 'id="time_m"');
    $ap = strpos($page, 'id="time_ap"');
    ok($h !== false && $sep !== false && $m !== false && $ap !== false, 'hour, separator, minute and ص/م are all in the form');
    ok($h < $sep && $sep < $m && $m < $ap, 'DOM order is hour, separator, minute, ص/م');

    // And a 9:00 ص booking reads that way in the list it lands in.
    $base = ['owner_id' => (string)$o, 'patient_id' => (string)cl_patient($o, 'لونا'),
        'vet_user_id' => (string)ap_vet_id(), 'date' => ap_today(), 'duration_min' => '30'];
    $t = $c->token('/appointments/new?owner_id=' . $o);
    eq($c->post('/appointments', ['_csrf' => $t, 'time_h' => '9', 'time_m' => '0', 'time_ap' => 'am'] + $base)->status, 303);
    has($c->get('/appointments')->body, 'من 9:00 ص إلى 9:30 ص');
});
