<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Clock;
use Clinic\Core\Context;
use Clinic\Core\Crypto;
use Clinic\Core\Db;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use Clinic\Repositories\Visits as VisitsRepo;
use DateTimeImmutable;
use DateTimeZone;

/**
 * الفحوصات: زيارة بتتفتح من موعد محجوز، بتتمشي على خطوات (wizard) وبتخلص بفحص مقفول.
 *
 * الخطوات، كل واحدة موضوع واحد على شاشتها:
 *   1 العلامات الحيوية · 2 الشكوى والفحص · 3 التشخيص وخطة العلاج · 4 الوصفة · 5 التحصين
 *   6 المرفقات · 7 المتابعة والإنهاء
 *
 * المسودة محفوظة في الداتابيز من أول خطوة: كل «التالي» بيحفظ الخطوة، وفيه حفظ تلقائي في نفس الخطوة،
 * فالتحديث أو الرجوع أو انقطاع الاتصال مش بيضيع شغل. الخطوة اللي فيها حقول مطلوبة مش بتعدّي غير لما تتكتب،
 * والرسالة بتسمّي الحقل.
 *
 * النص الطبي كله مشفّر AES-256-GCM. القراءة بصلاحية visit.read_clinical، وكل طبيب بيقرا فحوصاته هو بس —
 * الأدمن (visit.read_all) هو الوحيد اللي بيشوف كل الأطباء.
 *
 * الفحص بيتقفل، مش بيتمسح. بعد الإغلاق مفيش تعديل: الإضافة بس، عن طريق addendum مؤرخ باسم كاتبه.
 */
final class VisitsController
{
    public const MUCOUS = ['وردي', 'شاحب', 'أزرق', 'أصفر'];
    public const CRT = ['أقل من ثانيتين', 'أكتر من ثانيتين'];
    public const HYDRATION = ['طبيعي', 'جفاف بسيط', 'جفاف متوسط', 'جفاف شديد'];
    public const ROUTES = ['PO', 'IM', 'IV', 'SC', 'موضعي'];

    /** خطوات الفحص، بالترتيب. رقم الخطوة هو اللي في الـ URL. */
    public const STEPS = [
        1 => 'العلامات الحيوية',
        2 => 'الشكوى والفحص',
        3 => 'التشخيص وخطة العلاج',
        4 => 'الوصفة',
        5 => 'التحصين',
        6 => 'المرفقات',
        7 => 'المتابعة والإنهاء',
    ];
    private const MAX_MEDS = 20;
    private const REASON_FOLLOW_UP = 'متابعة فحص';

    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private Crypto $crypto,
    ) {
    }

    // ------------------------------------------------------------------ start

    /**
     * GET /visits/new?appointment_id=N — بيفتح المسودة (أو بيكمّلها لو موجودة) وبيدخل على الخطوة الأولى.
     * الفحص المفتوح هو نفسه المسودة: مفيش حالة تانية بين الاتنين.
     */
    public function start(Request $req): Response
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
            $visit = $this->find($cid, (int)$existing);
            if ($visit === null || !$this->mayTouch($visit)) {
                throw new HttpException(404);
            }
            if ((string)$visit['status'] !== 'open') {
                Context::$session?->flash('notice', 'الفحص ده مقفول خلاص.');
                return Response::redirect($req->url('/visits/' . (int)$visit['id']));
            }
            return Response::redirect($req->url('/visits/' . (int)$visit['id'] . '/wizard/1'));
        }

        $id = (int)$this->db->insert('visits', [
            'clinic_id' => $cid,
            'patient_id' => (int)$appointment['patient_id'],
            'vet_user_id' => (int)($appointment['vet_user_id'] ?? 0) ?: $this->uid(),
            'visit_at' => (string)$appointment['starts_at'],
            'appointment_id' => (int)$appointment['id'],
            'status' => 'open',
            'key_version' => $this->crypto->version(),
            'created_by' => $this->uid(),
        ]);
        $this->markAppointment($cid, (int)$appointment['id'], 'arrived');
        $this->audit->log($cid, $this->uid(), 'visit.started', 'visit', $id, [
            'appointment_id' => (int)$appointment['id'],
        ], $req->ip());
        return Response::redirect($req->url('/visits/' . $id . '/wizard/1'));
    }

    // ------------------------------------------------------------------ wizard

    /** GET /visits/{id}/wizard/{step} — شاشة خطوة واحدة، باللي اتحفظ فيها لحد دلوقتي. */
    public function wizard(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        $step = (int)($req->attrs['route']->params['step'] ?? 1);
        if (!isset(self::STEPS[$step])) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            Context::$session?->flash('notice', 'الفحص مقفول، مش بيتعدل.');
            return Response::redirect($req->url('/visits/' . (int)$visit['id']));
        }
        return Response::html($this->view->render('visits/wizard',
            $this->wizardVars($cid, $visit, $step)));
    }

    /** POST /visits/{id}/wizard/{step} — بيحفظ الخطوة، وبعدين «التالي» أو «إنهاء الفحص» في الخطوة الأخيرة. */
    public function step(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        $step = (int)($req->attrs['route']->params['step'] ?? 1);
        if (!isset(self::STEPS[$step])) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            return $this->back($req, '/visits/' . (int)$visit['id'], 'الفحص مقفول، مش بيتعدل.');
        }
        $in = $req->attrs['input'];
        $post = $req->post;
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $problem = $this->stepError($step, $in, $post, $tz);
        if ($problem !== null) {
            return $this->back($req, '/visits/' . (int)$visit['id'] . '/wizard/' . $step, $problem);
        }
        $this->stepSave($cid, $visit, $step, $in, $post, $tz);
        $this->audit->log($cid, $this->uid(), 'visit.step.saved', 'visit', (int)$visit['id'], ['step' => $step], $req->ip());

        if ($step === max(array_keys(self::STEPS))) {
            $now = Clock::ts();
            $this->db->update('visits', ['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now],
                ['clinic_id' => $cid, 'id' => (int)$visit['id']]);
            if ((int)($visit['appointment_id'] ?? 0) > 0) {
                $this->markAppointment($cid, (int)$visit['appointment_id'], 'done');
            }
            $this->audit->log($cid, $this->uid(), 'visit.closed', 'visit', (int)$visit['id'], [], $req->ip());
            Context::$session?->flash('notice', 'الفحص اتقفل. تقدر تطبع الروشتة من صفحة الفحص.');
            return Response::redirect($req->url('/visits/' . (int)$visit['id']));
        }

        Context::$session?->flash('notice', 'الخطوة اتحفظت.');
        return Response::redirect($req->url('/visits/' . (int)$visit['id'] . '/wizard/' . ($step + 1)));
    }

    /**
     * POST /visits/{id}/wizard/{step}/autosave — حفظ صامت لنفس الخطوة، من غير تحقق ومن غير انتقال.
     * بيستخدمه app.js كل ما المحتوى يتغير، فالتحديث أو الانقطاع مش بيضيع الكتابة.
     */
    public function autosave(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        $step = (int)($req->attrs['route']->params['step'] ?? 0);
        if (!isset(self::STEPS[$step])) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            return Response::json(['saved' => false, 'reason' => 'closed'], 409);
        }
        $vars = Layout::vars($this->db, $this->auth);
        $this->stepSave($cid, $visit, $step, $req->attrs['input'], $req->post, (string)$vars['clinicTz']);
        return Response::json(['saved' => true, 'at' => Clock::ts()]);
    }

    // ------------------------------------------------------------------ show / close / addendum / print

    /** GET /visits/{id} — الفحص كامل لصاحبه أو للأدمن، وبيانات أساسية لغيرهم. */
    public function show(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        $repo = new VisitsRepo($this->db);
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $mine = (int)($visit['vet_user_id'] ?? 0) === $this->uid();
        $admin = can('visit.read_all');
        $clinical = can('visit.read_clinical');
        // طبيب تاني: ممنوع يفتح الفحص أصلاً، مش بس يقرا نصه.
        if (!$admin && !$mine && $clinical) {
            throw new HttpException(404);
        }
        $canClinical = $clinical && ($admin || $mine);
        $open = (string)$visit['status'] === 'open';

        $text = [];
        $extras = [];
        $meds = [];
        $attachments = [];
        $addenda = [];
        $vaccines = [];
        $speciesFields = [];
        if ($canClinical) {
            $text = $this->clinicalText($visit);
            $extras = $this->extrasDecode($visit['extras_enc'] ?? null);
            $meds = $repo->medications($cid, (int)$visit['id']);
            $attachments = $repo->attachments($cid, (int)$visit['id']);
            foreach ($repo->addenda($cid, (int)$visit['id']) as $a) {
                $a['note'] = $this->crypto->unseal($a['note_enc'] ?? null);
                $addenda[] = $a;
            }
            $vaccines = $repo->vaccinations($cid, (int)$visit['id']);
            $speciesFields = $this->speciesFields($cid, (string)($visit['species_code'] ?? ''));
        }
        $when = $this->local((string)$visit['visit_at'], $tz);

        return Response::html($this->view->render('visits/show', $vars + [
            'title' => 'فحص',
            'visit' => $visit,
            'text' => $text,
            'vitals' => $this->vitalsRows($visit),
            'extras' => $extras,
            'speciesFields' => $speciesFields,
            'meds' => $meds,
            'attachments' => $attachments,
            'addenda' => $addenda,
            'vaccines' => $vaccines,
            'canClinical' => $canClinical,
            'when' => ar_date($when) . ' · ' . ar_time($when),
            'tz' => $tz,
            'followUp' => $visit['follow_up_on'] === null
                ? ''
                : ar_date($this->local((string)$visit['follow_up_on'] . ' 00:00:00', $tz)),
            'systems' => $this->chosenSystemRows($cid, (int)$visit['id']),
            'canWrite' => can('visit.write') && $open && ($admin || $mine),
            'canClose' => can('visit.close') && $open && ($admin || $mine),
            'canAddendum' => can('visit.close') && !$open && ($admin || $mine),
            'canPrint' => $canClinical,
            'mine' => $mine,
        ]));
    }

    /** GET /visits/{id}/edit — الفحص بقى wizard، فالرابط القديم بيدخل على الخطوة الأولى. */
    public function edit(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'open') {
            Context::$session?->flash('notice', 'الفحص مقفول، مش بيتعدل.');
            return Response::redirect($req->url('/visits/' . (int)$visit['id']));
        }
        return Response::redirect($req->url('/visits/' . (int)$visit['id'] . '/wizard/1'));
    }

    /** POST /visits/{id}/close — الفحص بيتقفل، مش بيتمسح. الموعد بيبقى خلص. */
    public function close(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] === 'closed') {
            Context::$session?->flash('notice', 'الفحص مقفول خلاص.');
            return Response::redirect($req->url('/visits/' . (int)$visit['id']));
        }
        $now = Clock::ts();
        $this->db->update('visits', ['status' => 'closed', 'closed_at' => $now, 'updated_at' => $now],
            ['clinic_id' => $cid, 'id' => (int)$visit['id']]);
        if ((int)($visit['appointment_id'] ?? 0) > 0) {
            $this->markAppointment($cid, (int)$visit['appointment_id'], 'done');
        }
        $this->audit->log($cid, $this->uid(), 'visit.closed', 'visit', (int)$visit['id'], [], $req->ip());
        Context::$session?->flash('notice', 'الفحص اتقفل.');
        return Response::redirect($req->url('/visits/' . (int)$visit['id']));
    }

    /** POST /visits/{id}/addenda — إضافة على فحص مقفول، من غير ما النص الأصلي يتغير. */
    public function addendum(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null || !$this->mayTouch($visit)) {
            throw new HttpException(404);
        }
        if ((string)$visit['status'] !== 'closed') {
            return $this->back($req, '/visits/' . (int)$visit['id'], 'الإضافة بتتكتب على فحص مقفول بس.');
        }
        $note = trim((string)($req->attrs['input']['note'] ?? ''));
        if ($note === '') {
            return $this->back($req, '/visits/' . (int)$visit['id'], 'اكتب نص الإضافة الأول.');
        }
        $id = (int)$this->db->insert('visit_addenda', [
            'clinic_id' => $cid,
            'visit_id' => (int)$visit['id'],
            'note_enc' => $this->crypto->seal(str_cut($note, 4000)),
            'created_by' => $this->uid(),
        ]);
        $this->audit->log($cid, $this->uid(), 'visit.addendum', 'visit', (int)$visit['id'], ['addendum_id' => $id], $req->ip());
        Context::$session?->flash('notice', 'الإضافة اتسجلت باسمك وبتاريخها.');
        return Response::redirect($req->url('/visits/' . (int)$visit['id']));
    }

    /** GET /visits/{id}/print — الروشتة A5: هوية العيادة، الطبيب، بيانات مختصرة، تشخيص، أدوية، متابعة. */
    public function prescription(Request $req): Response
    {
        $cid = $this->cid();
        $visit = $this->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($visit === null) {
            throw new HttpException(404);
        }
        $mine = (int)($visit['vet_user_id'] ?? 0) === $this->uid();
        if (!can('visit.read_clinical') || (!can('visit.read_all') && !$mine)) {
            throw new HttpException(404);
        }
        $repo = new VisitsRepo($this->db);
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $text = $this->clinicalText($visit);
        $meds = $repo->medications($cid, (int)$visit['id']);
        $injected = false;
        foreach ($meds as $m) {
            if ((int)($m['injected_in_clinic'] ?? 0) === 1) {
                $injected = true;
            }
        }
        $when = $this->local((string)$visit['visit_at'], $tz);

        return Response::html($this->view->render('visits/print', [
            'title' => 'روشتة ' . (string)$visit['patient_name'],
            'clinicName' => (string)$vars['clinicName'],
            'hasLogo' => (bool)$vars['hasLogo'],
            'doctor' => (string)($visit['vet_name'] ?? ''),
            'visit' => $visit,
            'diagnosis' => (string)($text['diagnosis'] ?? ''),
            'meds' => $meds,
            'injected' => $injected,
            'when' => ar_date($when),
            'followUp' => $visit['follow_up_on'] === null
                ? ''
                : ar_date($this->local((string)$visit['follow_up_on'] . ' 00:00:00', $tz)),
            'age' => $this->ageText($visit['birth_date'] ?? null, $tz),
            'sex' => $this->sexText((string)($visit['sex'] ?? '')),
        ], ''));
    }

    // ------------------------------------------------------------------ wizard data

    /** @return array<string,mixed> كل اللي شاشة الخطوة محتاجاه. */
    private function wizardVars(int $cid, array $visit, int $step): array
    {
        $repo = new VisitsRepo($this->db);
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $patient = $this->patient($cid, (int)$visit['patient_id']);
        $meds = [];
        foreach ($repo->medications($cid, (int)$visit['id']) as $m) {
            $meds[] = [
                'name' => (string)$m['drug_name'],
                'dose' => (string)($m['dose'] ?? ''),
                'route' => (string)($m['route'] ?? ''),
                'freq' => (string)($m['frequency'] ?? ''),
                'days' => (string)($m['duration'] ?? ''),
                'qty' => (string)($m['qty'] ?? ''),
                'injected' => (int)($m['injected_in_clinic'] ?? 0) === 1 ? '1' : '',
            ];
        }
        if ($meds === []) {
            $meds[] = $this->blankMed();
        }
        $local = $this->local((string)$visit['visit_at'], $tz);
        $last = max(array_keys(self::STEPS));

        return $vars + [
            'title' => 'فحص · ' . self::STEPS[$step],
            'step' => $step,
            'steps' => self::STEPS,
            'stepCount' => count(self::STEPS),
            'stepLabel' => self::STEPS[$step],
            'prevStep' => $step > 1 ? $step - 1 : null,
            'isLast' => $step === $last,
            'visit' => $visit,
            'patient' => $patient,
            'when' => ar_date($local) . ' · ' . ar_time($local),
            'v' => array_merge($this->blank(), $this->filled($visit)),
            'systems' => $this->systems($cid),
            'chosenSystems' => $this->chosenSystems($cid, (int)$visit['id']),
            'speciesFields' => $this->speciesFields($cid, (string)($patient['species_code'] ?? '')),
            'extras' => $this->extrasDecode($visit['extras_enc'] ?? null),
            'meds' => $meds,
            'vaccines' => $repo->vaccinations($cid, (int)$visit['id']),
            'attachments' => $repo->attachments($cid, (int)$visit['id']),
            'followUp' => $visit['follow_up_on'] === null
                ? ''
                : ar_date($this->local((string)$visit['follow_up_on'] . ' 00:00:00', $tz)),
            'action' => url('/visits/' . (int)$visit['id'] . '/wizard/' . $step),
            'autosaveUrl' => url('/visits/' . (int)$visit['id'] . '/wizard/' . $step . '/autosave'),
            'showUrl' => '/visits/' . (int)$visit['id'],
        ];
    }

    // ------------------------------------------------------------------ step validation / save

    /** الخطوة مش بتعدّي غير لما الحقول المطلوبة فيها تتكتب، والرسالة بتسمّي الحقل. */
    private function stepError(int $step, array $in, array $post, string $tz): ?string
    {
        return match ($step) {
            1 => $this->vitalsError($in),
            2 => trim((string)($in['complaint'] ?? '')) === ''
                ? 'الشكوى مطلوبة قبل ما تكمّل للخطوة اللي بعدها.'
                : null,
            3 => trim((string)($in['diagnosis'] ?? '')) === ''
                ? 'التشخيص مطلوب قبل ما تكمّل للخطوة اللي بعدها.'
                : null,
            4 => $this->medsInput($post)['error'],
            5 => $this->vaccineError($post, $tz),
            7 => $this->followUpError($in, $tz),
            default => null,
        };
    }

    /** بيحفظ حقول الخطوة بس، وبيسيب باقي الخطوات زي ما هي. */
    private function stepSave(int $cid, array $visit, int $step, array $in, array $post, string $tz): void
    {
        $id = (int)$visit['id'];
        $now = Clock::ts();
        switch ($step) {
            case 1:
                $this->db->update('visits', $this->vitalsRow($in) + ['updated_at' => $now],
                    ['clinic_id' => $cid, 'id' => $id]);
                break;
            case 2:
                $extras = $this->extrasInput($post, $this->speciesFields($cid, (string)($visit['species_code'] ?? '')));
                $this->db->update('visits', [
                    'symptoms_enc' => $this->crypto->seal(str_cut(trim((string)($in['complaint'] ?? '')), 2000)),
                    'exam_enc' => $this->crypto->seal(str_cut(trim((string)($in['exam'] ?? '')), 4000)),
                    'extras_enc' => $extras === []
                        ? null
                        : $this->crypto->seal((string)json_encode($extras, JSON_UNESCAPED_UNICODE)),
                    'updated_at' => $now,
                ], ['clinic_id' => $cid, 'id' => $id]);
                $this->db->run('DELETE FROM visit_systems WHERE clinic_id = ? AND visit_id = ?', [$cid, $id]);
                $this->saveSystems($cid, $id, $post);
                break;
            case 3:
                $this->db->update('visits', [
                    'diagnosis_enc' => $this->crypto->seal(str_cut(trim((string)($in['diagnosis'] ?? '')), 2000)),
                    'treatment_enc' => $this->crypto->seal(str_cut(trim((string)($in['treatment'] ?? '')), 4000)),
                    'notes_enc' => $this->crypto->seal(str_cut(trim((string)($in['notes'] ?? '')), 2000)),
                    'updated_at' => $now,
                ], ['clinic_id' => $cid, 'id' => $id]);
                break;
            case 4:
                $this->db->run('DELETE FROM visit_medications WHERE clinic_id = ? AND visit_id = ?', [$cid, $id]);
                $this->saveMeds($cid, $id, $this->medsInput($post)['rows']);
                break;
            case 5:
                $this->saveVaccine($cid, $id, (int)$visit['patient_id'], $post, $tz, (string)$visit['visit_at']);
                break;
            case 7:
                $date = $this->followUpDate($in, $tz);
                $this->db->update('visits', [
                    'follow_up_on' => $date,
                    'updated_at' => $now,
                ], ['clinic_id' => $cid, 'id' => $id]);
                $this->syncFollowUp($cid, $id, [
                    'starts_at' => $visit['visit_at'],
                    'owner_id' => $visit['owner_id'] ?? 0,
                    'patient_id' => $visit['patient_id'],
                    'vet_user_id' => $visit['vet_user_id'],
                ], (string)($date ?? ''),
                    $visit['follow_up_appointment_id'] === null ? null : (int)$visit['follow_up_appointment_id'], $tz);
                break;
            default:
                break; // الخطوة 6 مرفقات: الملفات بتترفع على مسارها، مفيش حقول بتتحفظ هنا
        }
    }

    /** @return array<string,mixed> أعمدة العلامات الحيوية، والقيمة الغلط بتتشال بدل ما توقف الحفظ */
    private function vitalsRow(array $in): array
    {
        $raw = static fn (string $k): string => trim((string)($in[$k] ?? ''));
        $weight = $raw('weight_g');
        $temp = $raw('temp_c');
        $hr = $raw('heart_rate');
        $rr = $raw('resp_rate');
        $bcs = $raw('bcs');
        $pain = $raw('pain');
        $mucous = $raw('mucous');
        $crt = $raw('crt');
        $hydration = $raw('hydration');
        return [
            'weight_g' => preg_match('/^[0-9]{1,7}$/', $weight) === 1 && (int)$weight > 0 ? (int)$weight : null,
            'temp_c' => preg_match('/^[0-9]{2}(\.[0-9])?$/', $temp) === 1 ? $temp : null,
            'heart_rate' => preg_match('/^[0-9]{1,3}$/', $hr) === 1 && (int)$hr > 0 && (int)$hr <= 400 ? (int)$hr : null,
            'resp_rate' => preg_match('/^[0-9]{1,3}$/', $rr) === 1 && (int)$rr > 0 && (int)$rr <= 400 ? (int)$rr : null,
            'bcs' => preg_match('/^[1-9]$/', $bcs) === 1 ? (int)$bcs : null,
            'pain' => preg_match('/^([0-9]|10)$/', $pain) === 1 ? (int)$pain : null,
            'mucous' => in_array($mucous, self::MUCOUS, true) ? $mucous : null,
            'crt' => in_array($crt, self::CRT, true) ? $crt : null,
            'hydration' => in_array($hydration, self::HYDRATION, true) ? $hydration : null,
        ];
    }

    private function vitalsError(array $in): ?string
    {
        $raw = static fn (string $k): string => trim((string)($in[$k] ?? ''));
        $weight = $raw('weight_g');
        if ($weight !== '' && (preg_match('/^[0-9]{1,7}$/', $weight) !== 1 || (int)$weight <= 0)) {
            return 'الوزن (بالجرام): رقم صحيح أكبر من صفر، أو سيبه فاضي.';
        }
        $temp = $raw('temp_c');
        if ($temp !== '' && preg_match('/^[0-9]{2}(\.[0-9])?$/', $temp) !== 1) {
            return 'الحرارة: رقم زي 38 أو 38.5.';
        }
        foreach (['heart_rate' => 'النبض', 'resp_rate' => 'التنفس'] as $k => $label) {
            $v = $raw($k);
            if ($v !== '' && (preg_match('/^[0-9]{1,3}$/', $v) !== 1 || (int)$v < 1 || (int)$v > 400)) {
                return $label . ': رقم من 1 لـ 400، أو سيبه فاضي.';
            }
        }
        $bcs = $raw('bcs');
        if ($bcs !== '' && preg_match('/^[1-9]$/', $bcs) !== 1) {
            return 'BCS: رقم من 1 لـ 9.';
        }
        $pain = $raw('pain');
        if ($pain !== '' && preg_match('/^([0-9]|10)$/', $pain) !== 1) {
            return 'درجة الألم: رقم من 0 لـ 10.';
        }
        foreach (['mucous' => self::MUCOUS, 'crt' => self::CRT, 'hydration' => self::HYDRATION] as $k => $allowed) {
            $v = $raw($k);
            if ($v !== '' && !in_array($v, $allowed, true)) {
                return 'اختيار غير معروف في العلامات الحيوية.';
            }
        }
        return null;
    }

    private function followUpError(array $in, string $tz): ?string
    {
        $date = trim((string)($in['follow_up_on'] ?? ''));
        if ($date === '') {
            return null;
        }
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $date) !== 1
            || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
            return 'تاريخ المتابعة مش تاريخ صحيح.';
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('Y-m-d');
        if ($date < $today) {
            return 'تاريخ المتابعة لازم يكون النهاردة أو بعده.';
        }
        return null;
    }

    private function followUpDate(array $in, string $tz): ?string
    {
        return $this->followUpError($in, $tz) === null && trim((string)($in['follow_up_on'] ?? '')) !== ''
            ? trim((string)$in['follow_up_on'])
            : null;
    }

    // ------------------------------------------------------------------ helpers: data

    /** الموعد مع الأسماء اللي الفورم محتاجها، أو null لو مش في العيادة دي. */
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

    /** الحيوان وصاحبه ونوعه — للفورم وللروشتة. */
    private function patient(int $cid, int $patientId): array
    {
        $rows = $this->db->all(
            'SELECT p.id, p.name, p.sex, p.birth_date, p.species_id, s.code AS species_code, s.name_ar AS species_name,'
            . ' o.id AS owner_id, o.full_name AS owner_name, o.phone_mobile AS owner_phone'
            . ' FROM patients p'
            . ' LEFT JOIN species s ON s.clinic_id = p.clinic_id AND s.id = p.species_id'
            . ' LEFT JOIN owners o ON o.clinic_id = p.clinic_id AND o.id = p.owner_id'
            . ' WHERE p.clinic_id = ? AND p.id = ?',
            [$cid, $patientId]
        );
        return $rows[0] ?? [];
    }

    /** فحص واحد مع الأسماء، وأعمدة *_enc لسه مقفولة. */
    private function find(int $cid, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $rows = $this->db->all(
            'SELECT v.*, o.full_name AS owner_name, o.phone_mobile AS owner_phone, p.name AS patient_name,'
            . ' p.sex AS sex, p.birth_date AS birth_date, s.name_ar AS species_name, s.code AS species_code,'
            . ' u.display_name AS vet_name, a.starts_at AS appointment_at, a.owner_id AS owner_id'
            . ' FROM visits v'
            . ' JOIN patients p ON p.clinic_id = v.clinic_id AND p.id = v.patient_id'
            . ' LEFT JOIN species s ON s.clinic_id = p.clinic_id AND s.id = p.species_id'
            . ' JOIN owners o ON o.clinic_id = p.clinic_id AND o.id = p.owner_id'
            . ' LEFT JOIN users u ON u.clinic_id = v.clinic_id AND u.id = v.vet_user_id'
            . ' LEFT JOIN appointments a ON a.clinic_id = v.clinic_id AND a.id = v.appointment_id'
            . ' WHERE v.clinic_id = ? AND v.id = ?',
            [$cid, $id]
        );
        return $rows[0] ?? null;
    }

    /** @return array<string,string> */
    private function clinicalText(array $visit): array
    {
        return [
            'complaint' => $this->crypto->unseal($visit['symptoms_enc'] ?? null),
            'exam' => $this->crypto->unseal($visit['exam_enc'] ?? null),
            'diagnosis' => $this->crypto->unseal($visit['diagnosis_enc'] ?? null),
            'treatment' => $this->crypto->unseal($visit['treatment_enc'] ?? null),
            'notes' => $this->crypto->unseal($visit['notes_enc'] ?? null),
        ];
    }

    /** @return array<string,string> */
    private function blank(): array
    {
        return [
            'weight_g' => '', 'temp_c' => '', 'heart_rate' => '', 'resp_rate' => '', 'mucous' => '',
            'crt' => '', 'hydration' => '', 'bcs' => '', 'pain' => '', 'complaint' => '', 'exam' => '',
            'diagnosis' => '', 'treatment' => '', 'notes' => '', 'follow_up_on' => '',
        ];
    }

    /** @return array<string,string> القيم المحفوظة، جاهزة للفورم. */
    private function filled(array $visit): array
    {
        $out = [];
        foreach (['weight_g', 'temp_c', 'heart_rate', 'resp_rate', 'mucous', 'crt', 'hydration', 'bcs', 'pain',
                  'follow_up_on'] as $k) {
            $out[$k] = $visit[$k] === null ? '' : (string)$visit[$k];
        }
        return $out + $this->clinicalText($visit);
    }

    /** @return array<string,string> */
    private function blankMed(): array
    {
        return ['name' => '', 'dose' => '', 'route' => '', 'freq' => '', 'days' => '', 'qty' => '', 'injected' => ''];
    }

    /**
     * صفوف الوصفة من الفورم. أي صف فاضي بيتشال، والصف اللي فيه اسم من غير جرعة بيرجع خطأ باسم الدواء.
     * @return array{rows:list<array<string,mixed>>,error:?string}
     */
    private function medsInput(array $post): array
    {
        $raw = $post['meds'] ?? [];
        if (!is_array($raw)) {
            return ['rows' => [], 'error' => null];
        }
        $rows = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $get = static fn (string $k): string => trim((string)($row[$k] ?? ''));
            $name = str_cut($get('name'), 255);
            $dose = str_cut($get('dose'), 100);
            $route = $get('route');
            $freq = str_cut($get('freq'), 100);
            $days = $get('days');
            $qty = $get('qty');
            $injected = $get('injected') === '1' ? 1 : 0;
            if ($name === '' && $dose === '' && $route === '' && $freq === '' && $days === '' && $qty === '') {
                continue;
            }
            if ($name === '') {
                return ['rows' => [], 'error' => 'في الوصفة صف فيه بيانات من غير اسم الدواء.'];
            }
            if ($dose === '') {
                return ['rows' => [], 'error' => 'جرعة الدواء «' . $name . '» مطلوبة.'];
            }
            if ($route !== '' && !in_array($route, self::ROUTES, true)) {
                return ['rows' => [], 'error' => 'طريقة إعطاء «' . $name . '» مش من الاختيارات.'];
            }
            if ($days !== '' && (preg_match('/^[0-9]{1,3}$/', $days) !== 1 || (int)$days < 1 || (int)$days > 365)) {
                return ['rows' => [], 'error' => 'مدة «' . $name . '» بالأيام: رقم من 1 لـ 365.'];
            }
            if ($qty !== '' && (preg_match('/^[0-9]{1,3}$/', $qty) !== 1 || (int)$qty < 1 || (int)$qty > 999)) {
                return ['rows' => [], 'error' => 'كمية «' . $name . '»: رقم من 1 لـ 999.'];
            }
            $rows[] = [
                'drug_name' => $name, 'dose' => $dose, 'route' => $route, 'frequency' => $freq,
                'duration' => $days, 'qty' => $qty === '' ? 1 : (int)$qty, 'injected_in_clinic' => $injected,
            ];
            if (count($rows) > self::MAX_MEDS) {
                return ['rows' => [], 'error' => 'الوصفة أطول من ' . self::MAX_MEDS . ' دواء.'];
            }
        }
        return ['rows' => $rows, 'error' => null];
    }

    /** @param list<array<string,mixed>> $rows */
    private function saveMeds(int $cid, int $visitId, array $rows): void
    {
        $i = 0;
        foreach ($rows as $r) {
            $this->db->insert('visit_medications', [
                'clinic_id' => $cid,
                'visit_id' => $visitId,
                'drug_name' => $r['drug_name'],
                'dose' => $r['dose'] === '' ? null : $r['dose'],
                'route' => $r['route'] === '' ? null : $r['route'],
                'frequency' => $r['frequency'] === '' ? null : $r['frequency'],
                'duration' => $r['duration'] === '' ? null : $r['duration'],
                'qty' => (int)$r['qty'],
                'injected_in_clinic' => (int)$r['injected_in_clinic'],
                'sort_order' => ($i += 10),
                'created_by' => $this->uid(),
            ]);
        }
    }

    /**
     * حقول النوع الزيادة: بتتقبل لو الكود بتاعها موجود في نوع الحيوان، والقيمة من الاختيارات لو الحقل قائمة.
     * @param list<array<string,mixed>> $fields
     * @return array<string,string>
     */
    private function extrasInput(array $post, array $fields): array
    {
        $raw = $post['extras'] ?? [];
        if (!is_array($raw) || $fields === []) {
            return [];
        }
        $out = [];
        foreach ($fields as $f) {
            $code = (string)$f['code'];
            $value = str_cut(trim((string)($raw[$code] ?? '')), 255);
            if ($value === '') {
                continue;
            }
            if ((string)$f['kind'] === 'select') {
                $options = array_map('trim', explode(',', (string)($f['options'] ?? '')));
                if (!in_array($value, $options, true)) {
                    continue;
                }
            }
            if ((string)$f['kind'] === 'number' && preg_match('/^[0-9]{1,6}(\.[0-9]{1,2})?$/', $value) !== 1) {
                continue;
            }
            $out[$code] = $value;
        }
        return $out;
    }

    /** @return array<string,string> */
    private function extrasDecode(?string $sealed): array
    {
        $json = $this->crypto->unseal($sealed);
        if (trim($json) === '') {
            return [];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && is_string($v) && trim($v) !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    /**
     * العلامات الحيوية اللي اتسجلت، بترتيب العرض، واللي فاضي بيتشال.
     * @return list<array{label:string,value:string}>
     */
    private function vitalsRows(array $visit): array
    {
        $rows = [];
        $add = static function (string $label, mixed $value, string $suffix = '') use (&$rows): void {
            if ($value === null || $value === '') {
                return;
            }
            $rows[] = ['label' => $label, 'value' => (string)$value . $suffix];
        };
        $add('الحرارة', $visit['temp_c'] ?? null, ' °C');
        $add('النبض', $visit['heart_rate'] ?? null, ' /د');
        $add('التنفس', $visit['resp_rate'] ?? null, ' /د');
        $add('الأغشية المخاطية', $visit['mucous'] ?? null);
        $add('CRT', $visit['crt'] ?? null);
        $add('الترطيب', $visit['hydration'] ?? null);
        $add('BCS', $visit['bcs'] ?? null);
        $add('درجة الألم', $visit['pain'] ?? null);
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function systems(int $cid): array
    {
        return $this->db->all(
            'SELECT id, name_ar FROM body_systems WHERE clinic_id = ? ORDER BY sort_order, id',
            [$cid]
        );
    }

    /** @return list<array<string,mixed>> */
    private function speciesFields(int $cid, string $speciesCode): array
    {
        return (new VisitsRepo($this->db))->speciesFields($cid, $speciesCode);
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

    /**
     * أنظمة الجسم المختارة في الفحص، بأسمائها، لعرض صفحة الفحص.
     * @return list<array<string,mixed>>
     */
    private function chosenSystemRows(int $cid, int $visitId): array
    {
        return $this->db->all(
            'SELECT s.id, s.name_ar FROM visit_systems vs'
            . ' JOIN body_systems s ON s.clinic_id = vs.clinic_id AND s.id = vs.body_system_id'
            . ' WHERE vs.clinic_id = ? AND vs.visit_id = ? ORDER BY s.sort_order, s.id',
            [$cid, $visitId]
        );
    }

    private function saveSystems(int $cid, int $visitId, array $post): void
    {
        $picked = $post['systems'] ?? [];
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

    /** تحصين اتعمل في الفحص: بيتسجل في vaccinations وبيظهر في متابعة التطعيمات. */
    private function saveVaccine(int $cid, int $visitId, int $patientId, array $post, string $tz, string $visitAt): void
    {
        $name = str_cut(trim((string)($post['vaccine_name'] ?? '')), 150);
        if ($name === '') {
            return;
        }
        $given = trim((string)($post['vaccine_given_on'] ?? ''));
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $given) !== 1) {
            $given = $this->local($visitAt, $tz)->format('Y-m-d');
        }
        $next = trim((string)($post['vaccine_next_due_on'] ?? ''));
        $exists = $this->db->value(
            'SELECT id FROM vaccinations WHERE clinic_id = ? AND visit_id = ? AND vaccine_name = ? LIMIT 1',
            [$cid, $visitId, $name]
        );
        if ($exists !== null && $exists !== false) {
            return;
        }
        $this->db->insert('vaccinations', [
            'clinic_id' => $cid,
            'patient_id' => $patientId,
            'visit_id' => $visitId,
            'vaccine_name' => $name,
            'given_on' => $given,
            'next_due_on' => $next === '' ? null : $next,
            'created_by' => $this->uid(),
        ]);
    }

    /** التحقق من حقول التحصين قبل أي كتابة. */
    private function vaccineError(array $post, string $tz): ?string
    {
        $name = trim((string)($post['vaccine_name'] ?? ''));
        if ($name === '') {
            return null;
        }
        foreach (['vaccine_given_on' => 'تاريخ التحصين', 'vaccine_next_due_on' => 'تاريخ الاستحقاق القادم'] as $k => $label) {
            $v = trim((string)($post[$k] ?? ''));
            if ($v === '') {
                continue;
            }
            if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $v) !== 1
                || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4))) {
                return $label . ' مش تاريخ صحيح.';
            }
        }
        $next = trim((string)($post['vaccine_next_due_on'] ?? ''));
        $given = trim((string)($post['vaccine_given_on'] ?? ''));
        if ($next !== '' && $given !== '' && $next < $given) {
            return 'تاريخ الاستحقاق القادم لازم يكون بعد تاريخ التحصين.';
        }
        return null;
    }

    /**
     * تاريخ المتابعة = موعد حقيقي في التقويم، بنفس توقيت الزيارة.
     * لو التاريخ اتشال، الموعد المولّد بيتلغي (مش بيتمسح) والربط بيتشال.
     */
    private function syncFollowUp(int $cid, int $visitId, array $source, string $date, ?int $existingId, string $tz): void
    {
        if ($date === '') {
            if ($existingId !== null && $existingId > 0) {
                $this->db->update('appointments',
                    ['status' => 'cancelled', 'updated_at' => Clock::ts()],
                    ['clinic_id' => $cid, 'id' => $existingId]);
                $this->db->update('visits', ['follow_up_appointment_id' => null], ['clinic_id' => $cid, 'id' => $visitId]);
            }
            return;
        }
        $localStart = $this->local((string)$source['starts_at'], $tz);
        $utc = (new DateTimeImmutable($date . ' ' . $localStart->format('H:i:s'), new DateTimeZone($tz)))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
        $ownerId = (int)($source['owner_id'] ?? 0);
        $patientId = (int)($source['patient_id'] ?? 0);
        if ($ownerId < 1 || $patientId < 1) {
            return;
        }
        if ($existingId !== null && $existingId > 0) {
            $found = $this->db->value('SELECT id FROM appointments WHERE clinic_id = ? AND id = ?', [$cid, $existingId]);
            if ($found !== null && $found !== false) {
                $this->db->update('appointments', [
                    'starts_at' => $utc,
                    'status' => 'booked',
                    'reason' => self::REASON_FOLLOW_UP,
                    'updated_at' => Clock::ts(),
                ], ['clinic_id' => $cid, 'id' => $existingId]);
                return;
            }
        }
        $apptId = (int)$this->db->insert('appointments', [
            'clinic_id' => $cid,
            'owner_id' => $ownerId,
            'patient_id' => $patientId,
            'vet_user_id' => (int)($source['vet_user_id'] ?? 0) ?: $this->uid(),
            'starts_at' => $utc,
            'duration_min' => 30,
            'reason' => self::REASON_FOLLOW_UP,
            'status' => 'booked',
            'created_by' => $this->uid(),
        ]);
        $this->db->update('visits', ['follow_up_appointment_id' => $apptId], ['clinic_id' => $cid, 'id' => $visitId]);
    }

    /** حالة الموعد: بيبدأ لما الفحص يبدأ (arrived) وبيخلص لما يتقفل (done). */
    private function markAppointment(int $cid, int $appointmentId, string $status): void
    {
        if ($appointmentId <= 0) {
            return;
        }
        $current = $this->db->value('SELECT status FROM appointments WHERE clinic_id = ? AND id = ?', [$cid, $appointmentId]);
        if ($current === null || $current === false) {
            return;
        }
        $current = (string)$current;
        if ($current === 'cancelled' || $current === 'no_show' || $current === $status) {
            return;
        }
        $this->db->update('appointments', ['status' => $status, 'updated_at' => Clock::ts()],
            ['clinic_id' => $cid, 'id' => $appointmentId]);
    }

    private function ageText(?string $birthDate, string $tz): string
    {
        $birth = trim((string)$birthDate);
        if ($birth === '') {
            return '';
        }
        try {
            $b = new DateTimeImmutable($birth, new DateTimeZone($tz));
        } catch (\Exception) {
            return '';
        }
        $now = new DateTimeImmutable('now', new DateTimeZone($tz));
        if ($b > $now) {
            return '';
        }
        $diff = $b->diff($now);
        if ($diff->y > 0) {
            return $diff->y . ' سنة' . ($diff->m > 0 ? ' و' . $diff->m . ' شهر' : '');
        }
        if ($diff->m > 0) {
            return $diff->m . ' شهر';
        }
        return max(1, $diff->d) . ' يوم';
    }

    private function sexText(string $sex): string
    {
        return match ($sex) {
            'male' => 'ذكر',
            'female' => 'أنثى',
            default => '',
        };
    }

    private function local(string $utc, string $tz): DateTimeImmutable
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz));
    }

    /** الطبيب بيعدل ويقفل فحوصاته هو؛ الأدمن بس هو اللي بيعدل أي فحص. */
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
