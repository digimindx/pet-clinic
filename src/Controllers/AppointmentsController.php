<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use Clinic\Repositories\Appointments;
use Clinic\Repositories\Owners;
use Clinic\Repositories\Patients;
use DateTimeImmutable;
use DateTimeZone;

/**
 * المواعيد: one clinic day at a time, with a week strip that shows how busy each day is, and booking from the
 * client page, the animal page or this screen.
 *
 * The secretary's screen: everything here is the client, the animal's name, the time, the doctor, the reason and
 * the status. No symptom, diagnosis or treatment is read or shown, so appointment.write can be given to
 * reception without exposing clinical data.
 *
 * Times are typed in the clinic's timezone and stored in UTC, so «مواعيد اليوم» is the clinic's day.
 */
final class AppointmentsController
{
    private const DURATIONS = [15, 30, 45, 60];

    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private Appointments $appointments,
        private Owners $owners,
        private Patients $patients,
    ) {
    }

    public function index(Request $req): Response
    {
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $today = new DateTimeImmutable('today', new DateTimeZone($tz));
        $date = $this->day((string)($req->attrs['input']['date'] ?? ''), $today);

        // الطبيب يشوف مواعيده هو بس. الأدمن والمدير (appointment.read_all) بيشوفوا كل العيادة.
        $scope = appt_scope();
        // الملغي مش بيظهر مع المواعيد العادية. زرار «ملغي» بيحوّل نفس اليوم لقائمة الملغية.
        $showCancelled = (string)($req->attrs['input']['show'] ?? '') === 'cancelled';
        [$from, $to] = $this->appointments->dayRange($date->format('Y-m-d'), $tz);
        $rows = $this->appointments->between($this->cid(), $from, $to, $scope, $showCancelled);

        // Week strip, Monday first, so the clinic sees the shape of the week without a grid.
        $monday = $date->modify('monday this week');
        [$wFrom] = $this->appointments->dayRange($monday->format('Y-m-d'), $tz);
        [, $wTo] = $this->appointments->dayRange($monday->modify('+6 days')->format('Y-m-d'), $tz);
        $counts = $this->appointments->countsByDay($this->cid(), $wFrom, $wTo, $tz, $scope, $showCancelled);
        $cancelledCount = $this->appointments->countBetween($this->cid(), $from, $to, $scope, true);
        $week = [];
        foreach (['الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت', 'الأحد'] as $i => $label) {
            $d = $monday->modify('+' . $i . ' days');
            $key = $d->format('Y-m-d');
            $week[] = [
                'date' => $key,
                'label' => $label,
                'day' => $d->format('j'),
                'count' => $counts[$key] ?? 0,
                'today' => $key === $today->format('Y-m-d'),
                'selected' => $key === $date->format('Y-m-d'),
            ];
        }

        $items = [];
        foreach ($rows as $row) {
            $local = (new DateTimeImmutable((string)$row['starts_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz));
            // «من 9:30 ص إلى 10:00 ص»: a bare 09:30 – 10:00 reads backwards in RTL and says nothing about ص/م.
            $row['when'] = ar_time_range($local, $local->modify('+' . (int)$row['duration_min'] . ' minutes'));
            $items[] = $row;
        }

        return Response::html($this->view->render('appointments/index', $vars + [
            'title' => 'المواعيد',
            'active' => 'appointments',
            'searchQ' => '',
            'date' => $date->format('Y-m-d'),
            'dateLabel' => ar_date($date),
            'isToday' => $date->format('Y-m-d') === $today->format('Y-m-d'),
            'prev' => $date->modify('-1 day')->format('Y-m-d'),
            'next' => $date->modify('+1 day')->format('Y-m-d'),
            'week' => $week,
            'items' => $items,
            'showCancelled' => $showCancelled,
            'cancelledCount' => $cancelledCount,
            'statusLabels' => Appointments::LABELS,
            'canWrite' => can('appointment.write'),
            'canVisit' => can('visit.write'),
            'seesAll' => $scope === null,
        ]));
    }

    public function create(Request $req): Response
    {
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $in = $req->attrs['input'];
        $today = new DateTimeImmutable('today', new DateTimeZone($tz));

        $ownerId = (int)($in['owner_id'] ?? 0);
        $patientId = (int)($in['patient_id'] ?? 0);
        $q = str_cut(trim((string)($in['q'] ?? '')), 100);
        $owner = $ownerId > 0 ? $this->owners->find($this->cid(), $ownerId) : null;
        if ($ownerId > 0 && $owner === null) {
            throw new HttpException(404);
        }

        $clock = $this->clockParts($in);

        return Response::html($this->view->render('appointments/form', $vars + [
            'title' => 'موعد جديد',
            'active' => 'appointments',
            'searchQ' => '',
            'owner' => $owner,
            'ownerId' => $ownerId,
            'patientId' => $patientId,
            // With no client chosen yet the form asks who the client is instead of offering a 500-row select.
            'q' => $q,
            'matches' => $owner === null ? $this->owners->forPicker($this->cid(), $q) : [],
            'animals' => $owner === null ? [] : $this->patients->forPicker($this->cid(), $ownerId),
            'doctors' => $this->appointments->doctors($this->cid()),
            'durations' => self::DURATIONS,
            'date' => $this->day((string)($in['date'] ?? ''), $today)->format('Y-m-d'),
            'clock' => $clock,
            'minutes' => $this->minuteOptions($clock['m']),
            'reason' => '',
            'clinicTz' => $tz,
        ]));
    }

    public function store(Request $req): Response
    {
        $in = $req->attrs['input'];
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $cid = $this->cid();
        $today = new DateTimeImmutable('today', new DateTimeZone($tz));

        $ownerId = (int)$in['owner_id'];
        $patientId = (int)($in['patient_id'] ?? 0);
        $vetId = (int)($in['vet_user_id'] ?? 0);
        $date = $this->day((string)$in['date'], $today)->format('Y-m-d');
        $duration = (int)($in['duration_min'] ?? 30);
        $reason = trim((string)($in['reason'] ?? ''));

        $back = '/appointments/new?owner_id=' . $ownerId
            . ($patientId > 0 ? '&patient_id=' . $patientId : '')
            . '&date=' . $date;

        $time = $this->composeTime($in);
        if ($time === null) {
            return $this->back($req, $back, 'اختار الساعة والدقيقة وص أو م.');
        }
        if (!in_array($duration, self::DURATIONS, true)) {
            $duration = 30;
        }
        if ($this->owners->find($cid, $ownerId) === null) {
            return $this->back($req, $back, 'العميل مش موجود في العيادة دي.');
        }
        if ($patientId > 0 && !$this->animalBelongsTo($patientId, $ownerId)) {
            return $this->back($req, $back, 'الحيوان المختار مش تابع للعميل ده.');
        }
        $doctor = null;
        foreach ($this->appointments->doctors($cid) as $d) {
            if ((int)$d['id'] === $vetId) {
                $doctor = $d;
                break;
            }
        }
        if ($doctor === null) {
            return $this->back($req, $back, 'اختار الطبيب المسؤول عن الموعد.');
        }

        $startsLocal = new DateTimeImmutable($date . ' ' . $time . ':00', new DateTimeZone($tz));
        $startsUtc = $startsLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if ($this->appointments->clash($cid, $vetId, $startsUtc, $duration)) {
            return $this->back($req, $back, 'الطبيب عنده موعد في الوقت ده. اختار وقت تاني أو طبيب تاني.');
        }

        $id = $this->appointments->create($cid, [
            'owner_id' => $ownerId,
            'patient_id' => $patientId > 0 ? $patientId : null,
            'vet_user_id' => $vetId,
            'starts_at' => $startsUtc,
            'duration_min' => $duration,
            'reason' => $reason === '' ? null : $reason,
        ], $this->uid());
        $this->audit->log($cid, $this->uid(), 'appointment.created', 'appointment', $id, [
            'fields' => array_values(array_filter(['owner_id', 'patient_id', 'vet_user_id', 'starts_at', 'duration_min', $reason === '' ? null : 'reason'])),
        ], $req->ip());

        Context::$session?->flash('notice', 'اتحجز الموعد: ' . ar_date($startsLocal) . ' الساعة ' . ar_time($startsLocal) . ' مع ' . (string)$doctor['display_name'] . '.');
        return Response::redirect($req->url('/appointments?date=' . $date));
    }

    /** GET /appointments/{id}/edit — تعديل الطبيب المسؤول أو الوقت. الطبيب يعدّل مواعيده هو بس. */
    public function edit(Request $req): Response
    {
        $cid = $this->cid();
        $appointment = $this->appointments->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($appointment === null || !$this->own($appointment)) {
            throw new HttpException(404);
        }
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $local = (new DateTimeImmutable((string)$appointment['starts_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($tz));
        $doctors = $this->appointments->doctors($cid);
        $vetId = (int)($appointment['vet_user_id'] ?? 0);
        $known = false;
        foreach ($doctors as $d) {
            if ((int)$d['id'] === $vetId) {
                $known = true;
                break;
            }
        }

        return Response::html($this->view->render('appointments/edit', $vars + [
            'title' => 'تعديل موعد',
            'active' => 'appointments',
            'searchQ' => '',
            'appointment' => $appointment,
            'date' => $local->format('Y-m-d'),
            'clock' => [
                'h' => (int)$local->format('g'),
                'm' => (int)$local->format('i'),
                'ap' => $local->format('a') === 'am' ? 'am' : 'pm',
            ],
            'minutes' => $this->minuteOptions((int)$local->format('i')),
            'durations' => self::DURATIONS,
            'doctors' => $doctors,
            'vetId' => $vetId,
            // الموعد القديم اللي الطبيب المسؤول عليه حساب مش طبيب (مدير النظام مثلًا): لازم يتحوّل لطبيب حقيقي.
            'legacyVet' => $vetId > 0 && !$known,
            'reason' => (string)($appointment['reason'] ?? ''),
            'duration' => (int)$appointment['duration_min'],
            'action' => url('/appointments/' . (int)$appointment['id']),
        ]));
    }

    /** POST /appointments/{id} — الطبيب المسؤول والوقت والمدة والسبب. */
    public function update(Request $req): Response
    {
        $cid = $this->cid();
        $appointment = $this->appointments->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($appointment === null || !$this->own($appointment)) {
            throw new HttpException(404);
        }
        $in = $req->attrs['input'];
        $vars = Layout::vars($this->db, $this->auth);
        $tz = (string)$vars['clinicTz'];
        $today = new DateTimeImmutable('today', new DateTimeZone($tz));
        $id = (int)$appointment['id'];
        $back = '/appointments/' . $id . '/edit';

        $date = $this->day((string)$in['date'], $today)->format('Y-m-d');
        $duration = (int)($in['duration_min'] ?? 30);
        $reason = trim((string)($in['reason'] ?? ''));
        $time = $this->composeTime($in);
        if ($time === null) {
            return $this->back($req, $back, 'اختار الساعة والدقيقة وص أو م.');
        }
        if (!in_array($duration, self::DURATIONS, true)) {
            $duration = 30;
        }
        $vetId = (int)($in['vet_user_id'] ?? 0);
        $doctor = null;
        foreach ($this->appointments->doctors($cid) as $d) {
            if ((int)$d['id'] === $vetId) {
                $doctor = $d;
                break;
            }
        }
        if ($doctor === null) {
            return $this->back($req, $back, 'اختار الطبيب المسؤول عن الموعد.');
        }
        $startsLocal = new DateTimeImmutable($date . ' ' . $time . ':00', new DateTimeZone($tz));
        $startsUtc = $startsLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        if ($this->appointments->clash($cid, $vetId, $startsUtc, $duration, $id)) {
            return $this->back($req, $back, 'الطبيب عنده موعد في الوقت ده. اختار وقت تاني أو طبيب تاني.');
        }

        $this->appointments->update($cid, $id, [
            'vet_user_id' => $vetId,
            'starts_at' => $startsUtc,
            'duration_min' => $duration,
            'reason' => $reason === '' ? null : $reason,
        ]);
        $this->audit->log($cid, $this->uid(), 'appointment.updated', 'appointment', $id, [
            'fields' => array_values(array_filter(['vet_user_id', 'starts_at', 'duration_min', $reason === '' ? null : 'reason'])),
        ], $req->ip());

        Context::$session?->flash('notice', 'الموعد اتعدل: ' . ar_date($startsLocal) . ' الساعة ' . ar_time($startsLocal) . ' مع ' . (string)$doctor['display_name'] . '.');
        return Response::redirect($req->url('/appointments?date=' . $date));
    }

    public function setStatus(Request $req): Response
    {
        $cid = $this->cid();
        $appointment = $this->appointments->find($cid, (int)($req->attrs['route']->params['id'] ?? 0));
        if ($appointment === null || !$this->own($appointment)) {
            throw new HttpException(404);
        }
        $status = (string)$req->attrs['input']['status'];
        $from = (string)$appointment['status'];
        $tz = (string)(Layout::vars($this->db, $this->auth)['clinicTz']);
        $day = (new DateTimeImmutable((string)$appointment['starts_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($tz))->format('Y-m-d');

        if ($from === $status) {
            Context::$session?->flash('notice', 'الحالة زي ما هي، مفيش تغيير.');
            return Response::redirect($req->url('/appointments?date=' . $day));
        }
        $this->appointments->setStatus($cid, (int)$appointment['id'], $status);
        $this->audit->log($cid, $this->uid(), 'appointment.status_changed', 'appointment', (int)$appointment['id'], [
            'from' => $from,
            'to' => $status,
        ], $req->ip());
        Context::$session?->flash('notice', 'الموعد بقى «' . (Appointments::LABELS[$status] ?? $status) . '».');
        return Response::redirect($req->url('/appointments?date=' . $day));
    }

    /**
     * The type-ahead behind the client box on the booking form. Answers with the client's identity only,
     * so reception can call it: no note, no visit, no clinical column.
     */
    public function lookupClients(Request $req): Response
    {
        $q = str_cut(trim((string)($req->attrs['input']['q'] ?? '')), 100);
        return Response::json([
            'q' => $q,
            'min' => 2,
            'clients' => $this->owners->forPicker($this->cid(), $q),
        ]);
    }

    /**
     * The animals of one client, for the booking form. Answers with id, name and species only.
     * An unknown or other-clinic client id is an empty list, not an error: the box was mid-typing.
     */
    public function lookupAnimals(Request $req): Response
    {
        $ownerId = (int)($req->attrs['input']['owner_id'] ?? 0);
        $owner = $ownerId > 0 ? $this->owners->find($this->cid(), $ownerId) : null;
        if ($owner === null) {
            return Response::json(['owner_id' => 0, 'animals' => []]);
        }
        return Response::json([
            'owner_id' => $ownerId,
            'owner_name' => (string)$owner['full_name'],
            'animals' => $this->patients->forPicker($this->cid(), $ownerId),
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The booking form posts three selects — الساعة، الدقيقة، ص/م — so the clock on screen is the clock that
     * gets stored. A raw 'HH:MM' is still accepted, for a hand-posted form and for anything already speaking it.
     * @return string|null 'HH:MM' in 24-hour form, or null when the three selects do not make a real time
     */
    private function composeTime(array $in): ?string
    {
        $raw = (string)($in['time'] ?? '');
        if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $raw) === 1) {
            return $raw;
        }
        $h = (int)($in['time_h'] ?? 0);
        $m = (int)($in['time_m'] ?? 0);
        $ap = (string)($in['time_ap'] ?? '');
        if ($h < 1 || $h > 12 || $m < 0 || $m > 59 || !in_array($ap, ['am', 'pm'], true)) {
            return null;
        }
        return sprintf('%02d:%02d', $h % 12 + ($ap === 'pm' ? 12 : 0), $m);
    }

    /** @return array{h:int,m:int,ap:string} what the three selects should show now */
    private function clockParts(array $in): array
    {
        $time = $this->composeTime($in) ?? '09:00';
        [$h24, $m] = array_map('intval', explode(':', $time));
        return [
            'h' => $h24 % 12 === 0 ? 12 : $h24 % 12,
            'm' => $m,
            'ap' => $h24 < 12 ? 'am' : 'pm',
        ];
    }

    /**
     * Minutes in fives, plus whatever minute the form arrived with, so an odd stored time is never
     * silently rounded by the select.
     * @return list<int>
     */
    private function minuteOptions(int $current): array
    {
        $list = [];
        for ($m = 0; $m < 60; $m += 5) {
            $list[] = $m;
        }
        if (!in_array($current, $list, true)) {
            $list[] = $current;
            sort($list);
        }
        return $list;
    }

    private function back(Request $req, string $path, string $message): Response
    {
        Context::$session?->flash('notice', $message);
        return Response::redirect($req->url($path));
    }

    /** A requested day, or today when it is missing or not a real date. */
    private function day(string $value, DateTimeImmutable $today): DateTimeImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return $today;
        }
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return $today;
        }
        return new DateTimeImmutable($value, $today->getTimezone());
    }

    private function animalBelongsTo(int $patientId, int $ownerId): bool
    {
        return $this->db->value(
            'SELECT 1 FROM patients WHERE clinic_id = ? AND id = ? AND owner_id = ? AND deleted_at IS NULL',
            [$this->cid(), $patientId, $ownerId]
        ) !== null;
    }

    /** الموعد بتاع الطبيب الحالي؟ الأدمن والمدير بيرجعوا true لأي موعد. */
    private function own(array $appointment): bool
    {
        return appt_scope() === null || (int)($appointment['vet_user_id'] ?? 0) === $this->uid();
    }

    private function cid(): int
    {
        return (int)(Context::$user['clinic_id'] ?? 0);
    }

    private function uid(): int
    {
        return (int)(Context::$user['id'] ?? 0);
    }
}
