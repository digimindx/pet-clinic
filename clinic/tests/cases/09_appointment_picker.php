<?php
declare(strict_types=1);

/**
 * حجز الموعد: البحث عن العميل بالكتابة، وقائمة الحيوانات اللي بتتبع العميل المختار.
 * الاتنين بيشتغلوا بـ JavaScript (طلب JSON) ومن غيره (فورم GET + لينكات).
 */

function pk_reset(): void
{
    foreach (['appointments', 'vaccination_followups', 'vaccinations', 'visits', 'patients', 'owners'] as $t) {
        TestEnv::$db->run('DELETE FROM ' . $t);
    }
}

test('appointment picker: typing filters clients by name or mobile, name-prefix first', function () {
    pk_reset();
    $sami = cl_owner('سامي علي', '01001112223');
    $mona = cl_owner('منى سعيد', '01001234567');
    $ahmed = cl_owner('أحمد فتحي', '01009998887');
    cl_patient($mona, 'لونا');
    cl_patient($mona, 'مشمش', 'cat');

    $c = cl_login();

    // name: both سامي and منى سعيد contain س, but سامي starts with it
    $r = $c->get('/appointments/clients?q=' . rawurlencode('س'));
    eq($r->status, 200);
    has((string)($r->headers['Content-Type'] ?? ''), 'application/json');
    $data = json_decode($r->body, true);
    ok(is_array($data) && isset($data['clients']), 'clients key');
    eq(count($data['clients']), 2, 'two clients match س');
    eq($data['clients'][0]['full_name'], 'سامي علي', 'a name that starts with the text comes first');
    eq((int)$data['clients'][0]['id'], $sami);
    eq($data['clients'][1]['full_name'], 'منى سعيد');
    eq((int)$data['clients'][1]['animal_count'], 2, 'the picker says how many animals');

    // mobile: part of the number is enough
    $data = json_decode($c->get('/appointments/clients?q=0100999')->body, true);
    eq(count($data['clients']), 1);
    eq((int)$data['clients'][0]['id'], $ahmed);

    // a narrower name narrows the list
    $data = json_decode($c->get('/appointments/clients?q=' . rawurlencode('منى'))->body, true);
    eq(count($data['clients']), 1);
    eq((int)$data['clients'][0]['id'], $mona);

    // nothing found is an empty list, not an error
    $r = $c->get('/appointments/clients?q=' . rawurlencode('ززز'));
    eq($r->status, 200);
    eq(count(json_decode($r->body, true)['clients']), 0);

    // a wildcard typed by the user is text, not a pattern
    eq(count(json_decode($c->get('/appointments/clients?q=' . rawurlencode('%'))->body, true)['clients']), 0);
    eq((int)$sami > 0, true);
});

test('appointment picker: the animal list follows the chosen client, with and without JavaScript', function () {
    pk_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($mona, 'لونا');
    $mish = cl_patient($mona, 'مشمش', 'cat');
    $empty = cl_owner('أحمد فتحي', '01009998887');

    $c = cl_login();

    // --- the JSON the type-ahead uses
    $data = json_decode($c->get('/appointments/animals?owner_id=' . $mona)->body, true);
    eq((int)$data['owner_id'], $mona);
    eq(count($data['animals']), 2);
    eq($data['animals'][0]['name'], 'لونا');
    has((string)$data['animals'][0]['species'], 'كلب');
    eq((int)$data['animals'][0]['id'], $luna);
    eq($data['animals'][1]['name'], 'مشمش');
    eq((int)$data['animals'][1]['id'], $mish);
    // identity and species only: nothing clinical, nothing about the visit history
    lacks($c->get('/appointments/animals?owner_id=' . $mona)->body, 'diagnosis');
    lacks($c->get('/appointments/animals?owner_id=' . $mona)->body, 'notes');

    // a client with no animals, and an id that is not a client here: an empty list, no 500
    eq(count(json_decode($c->get('/appointments/animals?owner_id=' . $empty)->body, true)['animals']), 0);
    $r = $c->get('/appointments/animals?owner_id=99999');
    eq($r->status, 200);
    eq(count(json_decode($r->body, true)['animals']), 0);

    // --- no JavaScript at all: the GET search renders the matches, each with a link that fixes the client
    $page = $c->get('/appointments/new?q=' . rawurlencode('منى'));
    eq($page->status, 200);
    has($page->body, 'name="q"', 'the plain search box is in the page');
    has($page->body, 'منى سعيد');
    has($page->body, '/appointments/new?owner_id=' . $mona, 'each match is a link that reloads with the client');

    // ... and that reload is the form with the client's animals, no JavaScript involved
    $page = $c->get('/appointments/new?owner_id=' . $mona);
    eq($page->status, 200);
    has($page->body, 'لونا');
    has($page->body, 'مشمش');
    has($page->body, 'name="owner_id"');
    has($page->body, 'value="' . $mona . '"');
    has($page->body, 'تحديث القائمة', 'the plain refresh button for a client with no JavaScript');
    has($page->body, 'value="' . $luna . '"', 'an animal from the client page can be preselected');

    // a client with no animals says so instead of showing an empty select
    has($c->get('/appointments/new?owner_id=' . $empty)->body, 'مفيهوش حيوانات مسجلة');
});

test('appointment picker: reception may search, readonly may not, and no clinical data is reachable', function () {
    pk_reset();
    $mona = cl_owner('منى سعيد', '01001234567');
    $luna = cl_patient($mona, 'لونا');
    TestEnv::$db->insert('visits', ['clinic_id' => cl_cid(), 'patient_id' => $luna,
        'vet_user_id' => (int)TestEnv::$db->value("SELECT id FROM users WHERE username = 'admin1'"),
        'visit_at' => '2026-05-01 09:00:00', 'diagnosis_enc' => 'Otitis externa', 'status' => 'closed']);

    $recep = cl_login('recep1', 'Recep-pass-12345');
    eq($recep->get('/appointments/clients?q=' . rawurlencode('منى'))->status, 200);
    eq($recep->get('/appointments/animals?owner_id=' . $mona)->status, 200);
    lacks($recep->get('/appointments/clients?q=' . rawurlencode('منى'))->body, 'Otitis');
    lacks($recep->get('/appointments/animals?owner_id=' . $mona)->body, 'Otitis');
    $form = $recep->get('/appointments/new?owner_id=' . $mona);
    lacks($form->body, 'Otitis');
    lacks($form->body, 'diagnosis');

    $ro = cl_login('ro1', 'Readonly-pass-123');
    eq($ro->get('/appointments/clients?q=' . rawurlencode('منى'))->status, 403);
    eq($ro->get('/appointments/animals?owner_id=' . $mona)->status, 403);

    // the client page is the other way in: it carries the booking link, per client and per animal
    $show = $recep->get('/clients/' . $mona)->body;
    has($show, '/appointments/new?owner_id=' . $mona, 'the client page books for that client');
    has($show, 'patient_id=' . $luna, 'and each animal books for itself');
    lacks($ro->get('/clients/' . $mona)->body, '/appointments/new?owner_id=' . $mona, 'readonly sees no booking link');

    // the client chosen by the picker still has to belong to the animal it books
    $other = cl_owner('أحمد فتحي', '01009998887');
    $t = $recep->token('/appointments/new?owner_id=' . $other);
    $recep->post('/appointments', ['_csrf' => $t, 'owner_id' => (string)$other, 'patient_id' => (string)$luna,
        'vet_user_id' => (string)(int)TestEnv::$db->value("SELECT id FROM users WHERE username = 'admin1'"),
        'date' => (new DateTimeImmutable('today', new DateTimeZone('Africa/Cairo')))->format('Y-m-d'),
        'time' => '09:00', 'duration_min' => '30']);
    eq((int)TestEnv::$db->value('SELECT COUNT(*) FROM appointments'), 0, 'animal of another client is refused');
});
