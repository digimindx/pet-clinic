<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Crypto;
use Clinic\Core\Db;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use DateTimeImmutable;
use DateTimeZone;

/**
 * الفحوصات: the visit that follows an appointment.
 *
 * Opened from a booked appointment, so the client, the animal, the doctor and the time are already right;
 * the vet adds the complaint, what the examination found, the diagnosis, the treatment or prescription,
 * notes, the weight and an optional follow-up date, and closes the visit when it is done.
 *
 * Clinical text (الشكوى، الفحص، التشخيص، العلاج، الملاحظات) is sealed with AES-256-GCM before it touches the
 * database: the columns are *_enc and the key lives outside the web root. Reading it back needs
 * visit.read_clinical — reception may see that a visit exists, its date, weight, doctor and status, and
 * nothing of what was written in it.
 *
 * Nothing here deletes: a visit is closed, never removed.
 */
final class VisitsController
{
    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private Crypto $crypto,
    ) {
    }

    /** GET /visits/new?appointment_id=N — the form, filled from the appointment. */
    public function create(Request $req): Response
    {
        $cid = $this->cid();
        $appointment = $this->appointment($cid, (int)($req->attrs['input']['appointment_id'] ?? 0));
        if ($appointment === null) {
            throw new HttpException(404);
        }
        if ((int)($appointment['patient_id'] ?? 0) < 1) {
            Context::$session?->flash('notice', 'الموعد ده مش مربوط بحيوان، اربطه بحيوان الأول قبل ما تبدأ الفحص.');
            return Response::redirect($req->url('/appointments?date=' . substr((string)$appointment['starts_at'], 0, 10)));
        }
        $existing = $this->db->value(
            'SELECT id FROM visits WHERE clinic_id = ? AND appointment_id = ? LIMIT 1',
            [$cid, (int)$appointment['id']]
        );
        if ($existing !== null && $existing !== false) {
            Context::$session?->flash('notice', 'الموعد ده اتفتح له فحص قبل كده.');
            return Response::redirect($req->url('/visits/' . (int)$existing));
        }

        $vars = Layout::vars($this->db, $this->auth);
        $local = $this->local((string)$appointment['starts_at'], (string)$vars['clinicTz']);

        return Response::html($this->view->render('visits/form', $vars + [
            'title' => 'فحص جديد',
            'appointment' => $appointment,
            'when' => ar_date($local) . ' · ' . ar_time($local),
            'systems' => $this->systems($cid),
            'chosenSystems' => [],
            'visit' => null,
            'v' => ['weight_g' => '', 'follow_up_on' => '', 'complaint' => '', 'exam' => '',
                'diagnosis' => '', 'treatment' => '', 'notes' => ''],
            'action' => url('/visits'),
            'backTo' => '/appointments?date=' . $local->format('Y-m-d'),
        ]));
    }

    /** POST /visits — seals the text and writes the visit. */
    public function store(Request $req): Response
    {
        $cid = $this->cid();
        $in = $req->attrs['input'];
        $appointment = $this->appointment($cid, (int)($in['appointment_id'] ?? 0));
        if ($appointment === null || (int)($appointment['patient_id'] ?? 0) < 1) {
            throw new HttpException(404);
        }
        $existing = $this->db->value(
            'SELECT id FROM visits WHERE clinic_id = ? AND appointment_id = ? LIMIT 1',
            [$cid, (int)$appointment['id']]
        );
        if ($existing !== null && $existing !== false) {
            return Response::redirect($req->url('/visits/' . (int)$existing));
        }

        $v = $this->fields($in);
        $problem = $this->check($v);
        if ($problem !== null) {
            return $this->back($req, '/visits/new?appointment_id=' . (int)$appointment['id'], $problem);
        }

        $id = $this->db->insert('visits', [
            'clinic_id' => $cid,
            'patient_id' => (int)$appointment['patient_id'], // مضمون > 0 من الجارد فوق
            'vet_user_id' => (int)($appointment['vet_user_id'] ?? 0) ?: null,
            'visit_at' => (string)$appointment['starts_at'],
            'weight_g' => $v['weight_g'] === '' ? null : (int)$v['weight_g'],
            'symptoms_enc' => $this->crypto->seal($v['complaint']),
            'exam_enc' => $this->crypto->seal($v['exam']),
            'diagnosis_enc' => $this->crypto->seal($v['diagnosis']),
            'treatment_enc' => $this->crypto->seal($v['treatment']),
            'notes_enc' => $this->crypto->seal($v['notes']),
            'follow_up_on' => $v['follow_up_on'] === '' ? null : $v['follow_up_on'],
            'appointment_id' => (int)$appointment['id'],
            'status' => 'open',
            'created_by' => $this->uid(),
        ]);
        $this->saveSystems($cid, (int)$id, $in);
        $this->audit->log($cid, $this->uid(), 'visit.created', 'visit', (int)$id, [
            'appointment_id' => (int)$appointment['id'],
            'fields' => array_values(array_filter(['symptoms', 'exam', 'diagnosis', 'treatment', 'notes',
                $v['weight_g'] === '' ? null : 'weight_g', $v['follow_up_on'] === '' ? null : 'follow_up_on'])),
        ], $req->ip());

        Context::$session?->flash('notice', 'الفحص اتسجل. تقدر ترجع تعدله وهو مفتوح.');
        return Response::redirect($req->url('/visits/' . (int)$id));
    }

    /** GET /visits/{id} — the record. Clinical text only with visit.read_clinical. */
    public function show(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        // كل طبيب يشوف فحوصاته هو. اللي معاه visit.read_all (الأدمن والمدير) بيشوف الكل.
        $mine = (int)($visit['vet_user_id'] ?? 0) === $this->uid();
        $canClinical = can('visit.read_clinical') && (can('visit.read_all') || $mine);
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];

        $text = [];
        if ($canClinical) {
            $text = [
                'complaint' => $this->crypto->unseal($visit['symptoms_enc'] ?? null),
                'exam' => $this->crypto->unseal($visit['exam_enc'] ?? null),
                'diagnosis' => $this->crypto->unseal($visit['diagnosis_enc'] ?? null),
                'treatment' => $this->crypto->unseal($visit['treatment_enc'] ?? null),
                'notes' => $this->crypto->unseal($visit['notes_enc'] ?? null),
            ];
        }

        return Response::html($this->view->render('visits/show', $vars + [
            'title' => 'فحص',
            'visit' => $visit,
            'text' => $text,
            'canClinical' => $canClinical,
            'when' => ar_date($this->local((string)$visit['visit_at'], $tz)) . ' · ' . ar_time($this->local((string)$visit['visit_at'], $tz)),
            'followUp' => $visit['follow_up_on'] === null ? '' : ar_date($this->local((string)$visit['follow_up_on'] . ' 00:00:00', $tz)),
            'systems' => $this->chosenSystems($cid, (int)$visit['id']),
            'canWrite' => can('visit.write') && (string)$visit['status'] === 'open' && (can('visit.read_all') || $mine),
            'canClose' => can('visit.close') && (string)$visit['status'] === 'open' && (can('visit.read_all') || $mine),
            'mine' => $mine,
        ]));
    }

    /** GET /visits/{id}/edit — only while the visit is open. */
    public function edit(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        if (!$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            Context::$session?->flash('notice', 'الفحص مقفول، مش بيتعدل.');
            return Response::redirect($req->url('/visits/' . (int)$visit['id']));
        }
        $vars = Layout::vars($this->db, $this->auth);
        return Response::html($this->view->render('visits/form', $vars + [
            'title' => 'تعديل فحص',
            'appointment' => ['owner_name' => $visit['owner_name'], 'patient_name' => $visit['patient_name'],
                'vet_name' => $visit['vet_name'], 'id' => $visit['appointment_id']],
            'when' => ar_date($this->local((string)$visit['visit_at'], (string)$vars['clinicTz'])) . ' · ' . ar_time($this->local((string)$visit['visit_at'], (string)$vars['clinicTz'])),
            'systems' => $this->systems($cid),
            'chosenSystems' => $this->chosenSystems($cid, (int)$visit['id']),
            'visit' => $visit,
            'v' => [
                'complaint' => $this->crypto->unseal($visit['symptoms_enc'] ?? null),
                'exam' => $this->crypto->unseal($visit['exam_enc'] ?? null),
                'diagnosis' => $this->crypto->unseal($visit['diagnosis_enc'] ?? null),
                'treatment' => $this->crypto->unseal($visit['treatment_enc'] ?? null),
                'notes' => $this->crypto->unseal($visit['notes_enc'] ?? null),
                'weight_g' => $visit['weight_g'] === null ? '' : (string)$visit['weight_g'],
                'follow_up_on' => $visit['follow_up_on'] === null ? '' : (string)$visit['follow_up_on'],
            ],
            'action' => url('/visits/' . (int)$visit['id']),
            'backTo' => '/visits/' . (int)$visit['id'],
        ]));
    }

    /** POST /visits/{id} — rewrite the text while open. Every field is re-sealed with a fresh IV. */
    public function update(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        if (!$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            return $this->back($req, '/visits/' . (int)$visit['id'], 'الفحص مقفول، مش بيتعدل.');
        }
        $in = $req->attrs['input'];
        $v = $this->fields($in);
        $problem = $this->check($v);
        if ($problem !== null) {
            return $this->back($req, '/visits/' . (int)$visit['id'] . '/edit', $problem);
        }
        $this->db->update('visits', [
            'weight_g' => $v['weight_g'] === '' ? null : (int)$v['weight_g'],
            'symptoms_enc' => $this->crypto->seal($v['complaint']),
            'exam_enc' => $this->crypto->seal($v['exam']),
            'diagnosis_enc' => $this->crypto->seal($v['diagnosis']),
            'treatment_enc' => $this->crypto->seal($v['treatment']),
            'notes_enc' => $this->crypto->seal($v['notes']),
            'follow_up_on' => $v['follow_up_on'] === '' ? null : $v['follow_up_on'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['clinic_id' => $cid, 'id' => (int)$visit['id']]);
        $this->db->run('DELETE FROM visit_systems WHERE clinic_id = ? AND visit_id = ?', [$cid, (int)$visit['id']]);
        $this->saveSystems($cid, (int)$visit['id'], $in);
        $this->audit->log($cid, $this->uid(), 'visit.updated', 'visit', (int)$visit['id'], [
            'fields' => ['symptoms', 'exam', 'diagnosis', 'treatment', 'notes', 'weight_g', 'follow_up_on', 'systems'],
        ], $req->ip());
        Context::$session?->flash('notice', 'التعديل اتحفظ.');
        return Response::redirect($req->url('/visits/' . (int)$visit['id']));
    }

    /** POST /visits/{id}/close — a visit is closed, never deleted. */
    public function close(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        if (!$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] === 'closed') {
            Context::$session?->flash('notice', 'الفحص مقفول خلاص.');
            return Response::redirect($req->url('/visits/' . (int)$visit['id']));
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->db->update('visits', ['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now],
            ['clinic_id' => $cid, 'id' => (int)$visit['id']]);
        $this->audit->log($cid, $this->uid(), 'visit.closed', 'visit', (int)$visit['id'], [], $req->ip());
        Context::$session?->flash('notice', 'الفحص اتقفل.');
        return Response::redirect($req->url('/visits/' . (int)$visit['id']));
    }

    // ---------------------------------------------------------------- helpers

    /** The appointment with the names the form needs, or null when it is not in this clinic. */
    private function appointment(int $cid, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rows = $this->db->all(
            'SELECT a.id, a.owner_id, a.patient_id, a.vet_user_id, a.starts_at, a.status,'
            . ' o.full_name AS owner_name, p.name AS patient_name, u.display_name AS vet_name'
            . ' FROM appointments a'
            . ' LEFT JOIN owners o ON o.clinic_id = a.clinic_id AND o.id = a.owner_id'
            . ' LEFT JOIN patients p ON p.clinic_id = a.clinic_id AND p.id = a.patient_id'
            . ' LEFT JOIN users u ON u.clinic_id = a.clinic_id AND u.id = a.vet_user_id'
            . ' WHERE a.clinic_id = ? AND a.id = ?',
            [$cid, $id]
        );
        return $rows[0] ?? null;
    }

    /** One visit plus the names, with the *_enc columns still sealed. */
    private function find(int $cid, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rows = $this->db->all(
            'SELECT v.*, o.full_name AS owner_name, p.name AS patient_name, u.display_name AS vet_name,'
            . ' a.starts_at AS appointment_at, a.owner_id AS owner_id'
            . ' FROM visits v'
            . ' JOIN patients p ON p.clinic_id = v.clinic_id AND p.id = v.patient_id'
            . ' JOIN owners o ON o.clinic_id = p.clinic_id AND o.id = p.owner_id'
            . ' LEFT JOIN users u ON u.clinic_id = v.clinic_id AND u.id = v.vet_user_id'
            . ' LEFT JOIN appointments a ON a.clinic_id = v.clinic_id AND a.id = v.appointment_id'
            . ' WHERE v.clinic_id = ? AND v.id = ?',
            [$cid, $id]
        );
        return $rows[0] ?? null;
    }

    /** @return array{complaint:string,exam:string,diagnosis:string,treatment:string,notes:string,weight_g:string,follow_up_on:string} */
    private function fields(array $in): array
    {
        $cut = static fn (string $k, int $n): string => str_cut(trim((string)($in[$k] ?? '')), $n);
        return [
            'complaint' => $cut('complaint', 2000),
            'exam' => $cut('exam', 4000),
            'diagnosis' => $cut('diagnosis', 2000),
            'treatment' => $cut('treatment', 4000),
            'notes' => $cut('notes', 2000),
            'weight_g' => trim((string)($in['weight_g'] ?? '')),
            'follow_up_on' => trim((string)($in['follow_up_on'] ?? '')),
        ];
    }

    /** @param array<string,string> $v */
    private function check(array $v): ?string
    {
        if ($v['weight_g'] !== '') {
            if (preg_match('/^[0-9]{1,7}$/', $v['weight_g']) !== 1 || (int)$v['weight_g'] <= 0) {
                return 'الوزن بالجرام: رقم صحيح أكبر من صفر، أو سيبه فاضي.';
            }
        }
        if ($v['follow_up_on'] !== '') {
            if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $v['follow_up_on']) !== 1
                || !checkdate((int)substr($v['follow_up_on'], 5, 2), (int)substr($v['follow_up_on'], 8, 2), (int)substr($v['follow_up_on'], 0, 4))) {
                return 'تاريخ المتابعة مش تاريخ صحيح.';
            }
        }
        if (trim($v['complaint'] . $v['exam'] . $v['diagnosis'] . $v['treatment'] . $v['notes']) === '') {
            return 'اكتب على الأقل الشكوى أو نتيجة الفحص.';
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    private function systems(int $cid): array
    {
        return $this->db->all(
            'SELECT id, name_ar FROM body_systems WHERE clinic_id = ? ORDER BY sort_order, id',
            [$cid]
        );
    }

    /** @return list<int> */
    private function chosenSystems(int $cid, int $visitId): array
    {
        $rows = $this->db->all(
            'SELECT body_system_id FROM visit_systems WHERE clinic_id = ? AND visit_id = ?',
            [$cid, $visitId]
        );
        return array_map(static fn (array $r): int => (int)$r['body_system_id'], $rows);
    }

    private function saveSystems(int $cid, int $visitId, array $in): void
    {
        $picked = $in['systems'] ?? [];
        if (!is_array($picked)) {
            return;
        }
        $valid = [];
        foreach ($this->systems($cid) as $s) {
            $valid[(int)$s['id']] = true;
        }
        foreach ($picked as $raw) {
            $id = (int)$raw;
            if ($id > 0 && isset($valid[$id])) {
                $this->db->insert('visit_systems', [
                    'clinic_id' => $cid, 'visit_id' => $visitId, 'body_system_id' => $id,
                ]);
            }
        }
    }

    private function local(string $utc, string $tz): DateTimeImmutable
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz));
    }

    /** A doctor may only change and close his own visits; admin and manager may touch any. */
    private function mayTouch(array $visit): bool
    {
        return can('visit.read_all') || (int)($visit['vet_user_id'] ?? 0) === $this->uid();
    }

    private function cid(): int
    {
        return (int)(Context::$user['clinic_id'] ?? 0);
    }

    private function uid(): int
    {
        return (int)(Context::$user['id'] ?? 0);
    }

    private function back(Request $req, string $path, string $message): Response
    {
        Context::$session?->flash('notice', $message);
        return Response::redirect($req->url($path));
    }
}
