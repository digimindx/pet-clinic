<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Clock;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use Clinic\Repositories\Lookups;
use Clinic\Repositories\Owners;
use Clinic\Repositories\Patients;
use Clinic\Repositories\Visits;
use DateTimeImmutable;
use DateTimeZone;

/**
 * العملاء والحيوانات: the client list with search, create/edit a client, one client's page with their
 * animals and each animal's visit list, and create/edit an animal.
 *
 * Rules this controller keeps:
 *  - every id from the URL is looked up inside the logged-in user's clinic, otherwise 404;
 *  - permission is declared on the route (routes.php), the page only hides buttons;
 *  - input arrives already filtered by the route's validation rules ($req->attrs['input']);
 *  - checks the Validator cannot express (uniqueness, dates, a breed that belongs to the chosen species)
 *    are done here and sent back to the form as field errors;
 *  - every create/update writes an audit row with the field NAMES only, never values.
 */
final class ClientsController
{
    private const PER_PAGE = 25;
    private const VISITS_PER_ANIMAL = 5;

    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private Owners $owners,
        private Patients $patients,
        private Lookups $lookups,
        private Visits $visits,
    ) {
    }

    // ---------------------------------------------------------------- list

    public function index(Request $req): Response
    {
        $in = $req->attrs['input'];
        $q = trim((string)($in['q'] ?? ''));
        $page = max(1, (int)($in['page'] ?? 1));
        $cid = $this->cid();
        $status = (string)($in['status'] ?? 'all');
        if (!in_array($status, ['all', 'active', 'inactive'], true)) {
            $status = 'all';
        }

        $res = $this->owners->search($cid, $q, $status, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $pages = max(1, (int)ceil($res['total'] / self::PER_PAGE));
        if ($page > $pages) {
            $page = $pages;
            $res = $this->owners->search($cid, $q, $status, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        }

        return Response::html($this->view->render('clients/index', $this->vars($q) + [
            'title' => 'العملاء والحيوانات',
            'rows' => $res['rows'],
            'total' => $res['total'],
            'q' => $q,
            'page' => $page,
            'pages' => $pages,
            'perPage' => self::PER_PAGE,
            'canWrite' => can('owner.write'),
            'status' => $status,
            'counts' => $this->owners->statusCounts($cid, $q),
        ]));
    }

    /**
     * Active or inactive. Nothing is deleted: an inactive client keeps every animal, every visit and stays
     * searchable, so the clinic can win them back later.
     */
    public function setStatus(Request $req): Response
    {
        $cid = $this->cid();
        $client = $this->findClient($req);
        $id = (int)$client['id'];
        $status = (string)$req->attrs['input']['status'];
        if ((string)$client['status'] === $status) {
            Context::$session?->flash('notice', 'الحالة زي ما هي، مفيش تغيير.');
            return Response::redirect($req->url('/clients/' . $id));
        }
        $this->owners->setStatus($cid, $id, $status);
        $this->audit->log($cid, $this->uid(), 'owner.status_changed', 'owner', $id, ['status' => $status], $req->ip());
        Context::$session?->flash('notice', $status === 'active'
            ? 'العميل رجع نشط.'
            : 'العميل بقى غير نشط. بياناته وحيواناته وزياراته محفوظة، وبيظهر في البحث وفي فلتر «غير نشط».');
        return Response::redirect($req->url('/clients/' . $id));
    }

    /**
     * CSV of every client that matches the current filter and search, so «غير نشط» exports in one click.
     * UTF-8 with a BOM so Excel opens the Arabic correctly, and an audit row with the row count and the filters.
     */
    public function export(Request $req): Response
    {
        $in = $req->attrs['input'];
        $q = trim((string)($in['q'] ?? ''));
        $status = (string)($in['status'] ?? 'all');
        if (!in_array($status, ['all', 'active', 'inactive'], true)) {
            $status = 'all';
        }
        $cid = $this->cid();
        $vars = $this->vars($q);
        $tz = (string)$vars['clinicTz'];
        $rows = $this->owners->allForExport($cid, $q, $status);

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, ['العميل', 'الموبايل', 'موبايل بديل', 'البريد', 'العنوان', 'الحالة', 'عدد الحيوانات', 'آخر زيارة', 'تاريخ التسجيل'], ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($fh, [
                (string)$r['full_name'],
                (string)$r['phone_mobile'],
                (string)($r['phone_alt'] ?? ''),
                (string)($r['email'] ?? ''),
                (string)($r['address'] ?? ''),
                (string)$r['status'] === 'active' ? 'نشط' : 'غير نشط',
                (string)(int)$r['animal_count'],
                dt_local($r['last_visit_at'] !== null ? (string)$r['last_visit_at'] : null, $tz),
                (string)$r['registered_on'],
            ], ',', '"', '\\');
        }
        rewind($fh);
        $csv = (string)stream_get_contents($fh);
        fclose($fh);

        $this->audit->log($cid, $this->uid(), 'owner.exported', 'owner', 0, [
            'rows' => count($rows),
            'status' => $status,
            'search' => $q !== '',
        ], $req->ip());
        $name = 'clients-' . $status . '-' . (new DateTimeImmutable('now', new DateTimeZone($tz)))->format('Y-m-d') . '.csv';
        return Response::text($csv)
            ->header('Content-Type', 'text/csv; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    // ---------------------------------------------------------------- client form

    public function create(Request $req): Response
    {
        return Response::html($this->view->render('clients/form', $this->vars() + $this->formState() + [
            'title' => 'عميل جديد',
            'client' => null,
            'action' => url('/clients'),
        ]));
    }

    public function store(Request $req): Response
    {
        $cid = $this->cid();
        $in = $req->attrs['input'];
        $data = $this->ownerData($in);
        if ($data['email'] !== null && $this->owners->emailTaken($cid, $data['email'])) {
            return $this->back('/clients/new', ['email' => 'هذا البريد مسجّل لعميل آخر.'], $in);
        }
        $id = $this->owners->create($cid, $data, $this->uid(), $this->today());
        $this->audit->log($cid, $this->uid(), 'owner.created', 'owner', $id, ['fields' => array_keys($data)], $req->ip());
        Context::$session?->flash('notice', 'تم إضافة العميل.');
        return Response::redirect($req->url('/clients/' . $id));
    }

    public function edit(Request $req): Response
    {
        $client = $this->findClient($req);
        return Response::html($this->view->render('clients/form', $this->vars() + $this->formState() + [
            'title' => 'تعديل العميل',
            'client' => $client,
            'action' => url('/clients/' . (int)$client['id']),
        ]));
    }

    public function update(Request $req): Response
    {
        $cid = $this->cid();
        $client = $this->findClient($req);
        $id = (int)$client['id'];
        $in = $req->attrs['input'];
        $data = $this->ownerData($in);
        if ($data['email'] !== null && $this->owners->emailTaken($cid, $data['email'], $id)) {
            return $this->back('/clients/' . $id . '/edit', ['email' => 'هذا البريد مسجّل لعميل آخر.'], $in);
        }
        $changed = [];
        foreach ($data as $k => $v) {
            if ((string)($client[$k] ?? '') !== (string)($v ?? '')) {
                $changed[] = $k;
            }
        }
        if ($changed === []) {
            Context::$session?->flash('notice', 'لا يوجد تغيير لحفظه.');
            return Response::redirect($req->url('/clients/' . $id));
        }
        $this->owners->update($cid, $id, array_intersect_key($data, array_flip($changed)));
        $this->audit->log($cid, $this->uid(), 'owner.updated', 'owner', $id, ['fields' => $changed], $req->ip());
        Context::$session?->flash('notice', 'تم حفظ التعديلات.');
        return Response::redirect($req->url('/clients/' . $id));
    }

    // ---------------------------------------------------------------- one client

    public function show(Request $req): Response
    {
        $cid = $this->cid();
        $client = $this->findClient($req);
        $animals = $this->patients->forOwner($cid, (int)$client['id']);
        $visits = $this->visits->recentByPatient($cid, array_column($animals, 'id'), self::VISITS_PER_ANIMAL, visit_scope());

        return Response::html($this->view->render('clients/show', $this->vars() + [
            'title' => (string)$client['full_name'],
            'client' => $client,
            'animals' => $animals,
            'visits' => $visits,
            'visitTotal' => $this->visits->countForOwner($cid, (int)$client['id'], visit_scope()),
            'visitsPerAnimal' => self::VISITS_PER_ANIMAL,
            'canWrite' => can('owner.write'),
            'canWriteAnimal' => can('patient.write'),
            'canVisit' => can('visit.read'),
        ]));
    }

    // ---------------------------------------------------------------- animal form

    public function newAnimal(Request $req): Response
    {
        $client = $this->findClient($req);
        return Response::html($this->view->render('clients/animal_form', $this->vars() + $this->formState() + $this->lookupVars() + [
            'title' => 'حيوان جديد',
            'client' => $client,
            'animal' => null,
            'action' => url('/clients/' . (int)$client['id'] . '/animals'),
        ]));
    }

    public function storeAnimal(Request $req): Response
    {
        $cid = $this->cid();
        $client = $this->findClient($req);
        $in = $req->attrs['input'];
        $data = $this->animalData($in);
        $errors = $this->animalErrors($cid, $data);
        if ($errors !== []) {
            return $this->back('/clients/' . (int)$client['id'] . '/animals/new', $errors, $in);
        }
        $id = $this->patients->create($cid, (int)$client['id'], $data, $this->uid());
        $this->audit->log($cid, $this->uid(), 'patient.created', 'patient', $id, ['fields' => array_keys($data)], $req->ip());
        Context::$session?->flash('notice', 'تم إضافة الحيوان.');
        return Response::redirect($req->url('/clients/' . (int)$client['id']));
    }

    public function editAnimal(Request $req): Response
    {
        $animal = $this->findAnimal($req);
        $client = $this->owners->find($this->cid(), (int)$animal['owner_id']);
        if ($client === null) {
            throw new HttpException(404);
        }
        return Response::html($this->view->render('clients/animal_form', $this->vars() + $this->formState() + $this->lookupVars() + [
            'title' => 'تعديل الحيوان',
            'client' => $client,
            'animal' => $animal,
            'action' => url('/animals/' . (int)$animal['id']),
        ]));
    }

    public function updateAnimal(Request $req): Response
    {
        $cid = $this->cid();
        $animal = $this->findAnimal($req);
        $id = (int)$animal['id'];
        $in = $req->attrs['input'];
        $data = $this->animalData($in);
        $errors = $this->animalErrors($cid, $data, $id);
        if ($errors !== []) {
            return $this->back('/animals/' . $id . '/edit', $errors, $in);
        }
        $changed = [];
        foreach ($data as $k => $v) {
            if ((string)($animal[$k] ?? '') !== (string)($v ?? '')) {
                $changed[] = $k;
            }
        }
        if ($changed === []) {
            Context::$session?->flash('notice', 'لا يوجد تغيير لحفظه.');
            return Response::redirect($req->url('/clients/' . (int)$animal['owner_id']));
        }
        $this->patients->update($cid, $id, array_intersect_key($data, array_flip($changed)));
        $this->audit->log($cid, $this->uid(), 'patient.updated', 'patient', $id, ['fields' => $changed], $req->ip());
        Context::$session?->flash('notice', 'تم حفظ التعديلات.');
        return Response::redirect($req->url('/clients/' . (int)$animal['owner_id']));
    }

    // ---------------------------------------------------------------- lookups + mapping

    /** @return array<string,mixed> */
    private function findClient(Request $req): array
    {
        $id = (int)($req->attrs['route']->params['id'] ?? 0);
        $client = $id > 0 ? $this->owners->find($this->cid(), $id) : null;
        if ($client === null) {
            throw new HttpException(404);
        }
        return $client;
    }

    /** @return array<string,mixed> */
    private function findAnimal(Request $req): array
    {
        $id = (int)($req->attrs['route']->params['id'] ?? 0);
        $animal = $id > 0 ? $this->patients->find($this->cid(), $id) : null;
        if ($animal === null) {
            throw new HttpException(404);
        }
        return $animal;
    }

    /** @return array<string,mixed> shared template values: clinic header, nav state, header search box */
    private function vars(string $searchQ = ''): array
    {
        return Layout::vars($this->db, $this->auth) + ['active' => 'clients', 'searchQ' => $searchQ];
    }

    /** @return array<string,mixed> the reference lists the animal form needs */
    private function lookupVars(): array
    {
        $cid = $this->cid();
        return [
            'species' => $this->lookups->species($cid),
            'breeds' => $this->lookups->breeds($cid),
            'coats' => $this->lookups->coatTypes($cid),
            'registries' => $this->lookups->microchipRegistries($cid),
            'today' => $this->today(),
        ];
    }

    /**
     * @param array<string,mixed> $in validated input
     * @return array<string,mixed> exactly the columns of owners this module edits
     */
    private function ownerData(array $in): array
    {
        return [
            'full_name' => (string)$in['full_name'],
            'phone_mobile' => self::phone((string)$in['phone_mobile']),
            'phone_alt' => self::phone((string)($in['phone_alt'] ?? '')),
            'email' => isset($in['email']) && $in['email'] !== null ? strtolower((string)$in['email']) : null,
            'address' => $in['address'] ?? null,
            'notes' => $in['notes'] ?? null,
        ];
    }

    /**
     * @param array<string,mixed> $in
     * @return array<string,mixed> exactly the columns of patients this module edits
     */
    private function animalData(array $in): array
    {
        $breedId = isset($in['breed_id']) && $in['breed_id'] !== null && (int)$in['breed_id'] > 0 ? (int)$in['breed_id'] : null;
        $breedText = isset($in['breed_text']) && $in['breed_text'] !== null && $in['breed_text'] !== '' ? (string)$in['breed_text'] : null;
        return [
            'name' => (string)$in['name'],
            'species_id' => (int)$in['species_id'],
            // A typed breed wins over the list, so the two can never contradict each other in the row.
            'breed_id' => $breedText !== null ? null : $breedId,
            'breed_text' => $breedText,
            'sex' => (string)$in['sex'],
            'color' => $in['color'] ?? null,
            'coat_type_id' => isset($in['coat_type_id']) && $in['coat_type_id'] !== null && (int)$in['coat_type_id'] > 0 ? (int)$in['coat_type_id'] : null,
            'birth_date' => $in['birth_date'] ?? null,
            'birth_date_approx' => isset($in['birth_date_approx']) ? 1 : 0,
            'microchip_no' => isset($in['microchip_no']) && $in['microchip_no'] !== null ? strtoupper((string)$in['microchip_no']) : null,
            'microchip_registry_id' => isset($in['microchip_registry_id']) && $in['microchip_registry_id'] !== null && (int)$in['microchip_registry_id'] > 0 ? (int)$in['microchip_registry_id'] : null,
            'temperament' => $in['temperament'] ?? null,
            'neutered' => isset($in['neutered']) ? 1 : 0,
            'deceased_on' => $in['deceased_on'] ?? null,
            'notes' => $in['notes'] ?? null,
        ];
    }

    /**
     * The checks the Validator cannot express: does the reference id belong to this clinic, is the breed
     * the one of the chosen species, is the microchip free, and are the dates real and in the past.
     * @param array<string,mixed> $data
     * @return array<string,string> field => Arabic message
     */
    private function animalErrors(int $cid, array $data, ?int $exceptId = null): array
    {
        $errors = [];
        if (!$this->lookups->exists('species', $cid, (int)$data['species_id'])) {
            $errors['species_id'] = 'اختر النوع من القائمة.';
        }
        if ($data['breed_id'] !== null) {
            $species = $this->lookups->breedSpecies($cid, (int)$data['breed_id']);
            if ($species === null) {
                $errors['breed_id'] = 'السلالة غير موجودة.';
            } elseif ($species !== (int)$data['species_id']) {
                $errors['breed_id'] = 'السلالة المختارة لا تنتمي لهذا النوع.';
            }
        }
        if ($data['coat_type_id'] !== null && !$this->lookups->exists('coat_types', $cid, (int)$data['coat_type_id'])) {
            $errors['coat_type_id'] = 'نوع الشعر غير موجود.';
        }
        if ($data['microchip_registry_id'] !== null && !$this->lookups->exists('microchip_registries', $cid, (int)$data['microchip_registry_id'])) {
            $errors['microchip_registry_id'] = 'جهة المايكروشيب غير موجودة.';
        }
        $today = $this->today();
        if ($data['birth_date'] !== null) {
            if (!self::isDate((string)$data['birth_date'])) {
                $errors['birth_date'] = 'تاريخ الميلاد غير صحيح (YYYY-MM-DD).';
            } elseif ((string)$data['birth_date'] > $today) {
                $errors['birth_date'] = 'تاريخ الميلاد لا يكون في المستقبل.';
            }
        }
        if ($data['deceased_on'] !== null) {
            if (!self::isDate((string)$data['deceased_on'])) {
                $errors['deceased_on'] = 'تاريخ الوفاة غير صحيح (YYYY-MM-DD).';
            } elseif ((string)$data['deceased_on'] > $today) {
                $errors['deceased_on'] = 'تاريخ الوفاة لا يكون في المستقبل.';
            } elseif ($data['birth_date'] !== null && (string)$data['deceased_on'] < (string)$data['birth_date']) {
                $errors['deceased_on'] = 'تاريخ الوفاة قبل تاريخ الميلاد.';
            }
        }
        if ($data['microchip_no'] !== null && $this->patients->microchipTaken($cid, (string)$data['microchip_no'], $exceptId)) {
            $errors['microchip_no'] = 'رقم المايكروشيب مسجّل لحيوان آخر.';
        }
        return $errors;
    }

    // ---------------------------------------------------------------- small helpers

    private function cid(): int
    {
        return (int)(Context::$user['clinic_id'] ?? 0);
    }

    private function uid(): int
    {
        return (int)(Context::$user['id'] ?? 0);
    }

    /** Today in the clinic's timezone, as the DATE columns expect it. */
    private function today(): string
    {
        return Clock::now()->setTimezone($this->tz())->format('Y-m-d');
    }

    /** The clinic's timezone, read straight from the clinic row (never through Layout::vars, which pulls flashes). */
    private function tz(): DateTimeZone
    {
        $clinic = $this->auth->clinic();
        return new DateTimeZone((string)($clinic['timezone'] ?? 'Africa/Cairo'));
    }

    /** Phones are stored without spaces, dashes or brackets: 0100 123 4567 -> 01001234567. */
    private static function phone(string $s): ?string
    {
        $s = (string)preg_replace('/[\s()\-]+/', '', trim($s));
        return $s === '' ? null : $s;
    }

    private static function isDate(string $s): bool
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d instanceof DateTimeImmutable && $d->format('Y-m-d') === $s;
    }

    /** @return array{errors:array<string,string>,old:array<string,mixed>} what the user typed last time */
    private function formState(): array
    {
        $s = Context::$session;
        return [
            'errors' => $s?->pullFlash('errors', []) ?? [],
            'old' => $s?->pullFlash('old', []) ?? [],
        ];
    }

    /**
     * Send the user back to a form with field errors and what they typed (never a password: there are none here).
     * @param array<string,string> $errors @param array<string,mixed> $old
     */
    private function back(string $to, array $errors, array $old = []): Response
    {
        $s = Context::$session;
        $s?->flash('errors', $errors);
        $keep = [];
        foreach ($old as $k => $v) {
            if (is_string($k) && (is_string($v) || is_int($v))) {
                $keep[$k] = str_cut((string)$v, 200);
            }
        }
        if ($keep !== []) {
            $s?->flash('old', $keep);
        }
        return Response::redirect(url($to));
    }
}
