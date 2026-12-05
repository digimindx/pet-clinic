<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Settings;
use Clinic\Core\View;
use Clinic\Repositories\FollowUps;
use DateTimeImmutable;
use DateTimeZone;

/**
 * متابعة التطعيمات: the animals whose vaccination is due inside the clinic's window or already overdue,
 * with the client's name and phone, and «تم التواصل» which writes one call-log row.
 *
 * The window is the setting vaccination_due_days (default 7, allowed 1..90) and is read on every request,
 * so changing it in الإعدادات changes the list immediately with no cache to clear.
 * «متأخر» is measured against today in the clinic's timezone, not the server's.
 */
final class FollowUpsController
{
    private const DEFAULT_DAYS = 7;
    private const MAX_DAYS = 90;
    private const FILTERS = ['all', 'overdue', 'soon', 'pending', 'contacted'];
    public const OUTCOME_LABELS = ['booked' => 'تم الحجز', 'refused' => 'رفض', 'no_answer' => 'مردش'];

    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private FollowUps $followUps,
        private Settings $settings,
    ) {
    }

    public function index(Request $req): Response
    {
        $in = $req->attrs['input'];
        $q = trim((string)($in['q'] ?? ''));
        $filter = (string)($in['filter'] ?? 'all');
        if (!in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }

        $vars = Layout::vars($this->db, $this->auth);
        $days = $this->days();
        $today = new DateTimeImmutable('today', new DateTimeZone((string)$vars['clinicTz']));
        $cutoff = $today->modify('+' . $days . ' days')->format('Y-m-d');

        $contacts = $this->followUps->lastContacts($this->cid());
        $items = [];
        $counts = ['all' => 0, 'overdue' => 0, 'soon' => 0, 'pending' => 0, 'contacted' => 0];
        foreach ($this->followUps->due($this->cid(), $cutoff, $q) as $row) {
            $due = new DateTimeImmutable((string)$row['next_due_on'], new DateTimeZone((string)$vars['clinicTz']));
            $left = (int)$today->diff($due)->format('%r%a'); // + = days left, - = days late
            $key = (int)$row['patient_id'] . '|' . (string)$row['vaccine_name'];
            $contact = $contacts[$key] ?? null;
            $row['days_left'] = $left;
            $row['contact'] = $contact;
            $counts['all']++;
            if ($left < 0) {
                $counts['overdue']++;
            } else {
                $counts['soon']++;
            }
            if ($contact === null) {
                $counts['pending']++;
            } else {
                $counts['contacted']++;
            }
            if ($this->keep($filter, $left, $contact)) {
                $items[] = $row;
            }
        }

        return Response::html($this->view->render('follow_ups/vaccinations', $vars + [
            'title' => 'متابعة التطعيمات',
            'active' => 'followups',
            'searchQ' => $q,
            'items' => $items,
            'counts' => $counts,
            'q' => $q,
            'filter' => $filter,
            'days' => $days,
            'canContact' => can('vaccination.write'),
            'outcomeLabels' => self::OUTCOME_LABELS,
        ]));
    }

    public function contact(Request $req): Response
    {
        $in = $req->attrs['input'];
        $cid = $this->cid();
        $tz = (string)(Layout::vars($this->db, $this->auth)['clinicTz'] ?? 'Africa/Cairo');
        $cutoff = (new DateTimeImmutable('today', new DateTimeZone($tz)))
            ->modify('+' . $this->days() . ' days')->format('Y-m-d');
        $vaccine = trim((string)$in['vaccine']);
        $item = $this->followUps->dueItem($cid, (int)$in['patient_id'], $cutoff, $vaccine);
        if ($item === null) {
            Context::$session?->flash('notice', 'التطعيم ده مش مستحق في النافذة الحالية، فمفيش حاجة اتسجلت.');
            return Response::redirect($req->url('/follow-ups/vaccinations'));
        }
        $outcome = (string)$in['outcome'];
        $note = trim((string)($in['note'] ?? ''));
        $id = $this->followUps->recordContact($cid, $item, $outcome, $note === '' ? null : $note, $this->uid());
        $this->audit->log($cid, $this->uid(), 'vaccination.contacted', 'vaccination_followup', $id, [
            'patient_id' => (int)$item['patient_id'],
            'outcome' => $outcome,
            'fields' => $note === '' ? ['outcome'] : ['outcome', 'note'],
        ], $req->ip());
        Context::$session?->flash('notice', 'اتسجل التواصل: ' . (self::OUTCOME_LABELS[$outcome] ?? ''));
        return Response::redirect($req->url('/follow-ups/vaccinations'));
    }

    /** @param array<string,mixed>|null $contact */
    private function keep(string $filter, int $left, ?array $contact): bool
    {
        return match ($filter) {
            'overdue' => $left < 0,
            'soon' => $left >= 0,
            'pending' => $contact === null,
            'contacted' => $contact !== null,
            default => true,
        };
    }

    private function days(): int
    {
        $v = (int)$this->settings->get($this->cid(), 'vaccination_due_days', (string)self::DEFAULT_DAYS);
        return ($v >= 1 && $v <= self::MAX_DAYS) ? $v : self::DEFAULT_DAYS;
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
