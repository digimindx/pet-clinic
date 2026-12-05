<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Clock;
use Clinic\Core\Db;
use Clinic\Core\Like;

/**
 * متابعة التطعيمات.
 *
 * A due item is one animal + one vaccine, taken from the LATEST vaccination of that vaccine for that animal:
 * next_due_on is what the clinic wrote when the dose was given, and an older dose with an older due date is
 * not a second item. Deceased animals and soft-deleted patients/clients never appear.
 *
 * The call log (vaccination_followups) is append-only: every «تم التواصل» adds a row with who called, when,
 * the outcome and an optional note. Nothing is overwritten, so a second call is visible as history.
 */
final class FollowUps
{
    public const OUTCOMES = ['booked', 'refused', 'no_answer'];

    public function __construct(private Db $db)
    {
    }

    /**
     * @return list<array<string,mixed>> one row per animal+vaccine due on or before $cutoff
     */
    public function due(int $clinicId, string $cutoff, string $q = ''): array
    {
        $where = [
            'v.clinic_id = ?',
            'v.next_due_on IS NOT NULL',
            'v.next_due_on <= ?',
            'p.deleted_at IS NULL',
            'p.deceased_on IS NULL',
            'o.deleted_at IS NULL',
            'NOT EXISTS (SELECT 1 FROM vaccinations v2 WHERE v2.clinic_id = v.clinic_id'
            . ' AND v2.patient_id = v.patient_id AND v2.vaccine_name = v.vaccine_name'
            . ' AND (v2.given_on > v.given_on OR (v2.given_on = v.given_on AND v2.id > v.id)))',
        ];
        $params = [$clinicId, $cutoff];
        if ($q !== '') {
            $esc = " ESCAPE '" . Like::ESCAPE . "'";
            $where[] = '(LOWER(p.name) LIKE ?' . $esc . ' OR LOWER(o.full_name) LIKE ?' . $esc
                . ' OR LOWER(o.phone_mobile) LIKE ?' . $esc . ')';
            $like = Like::contains(strtolower($q));
            array_push($params, $like, $like, $like);
        }
        return $this->db->all(
            'SELECT v.id AS vaccination_id, v.vaccine_name, v.given_on, v.next_due_on,'
            . ' p.id AS patient_id, p.name AS patient_name,'
            . ' o.id AS owner_id, o.full_name, o.phone_mobile, o.status AS owner_status'
            . ' FROM vaccinations v'
            . ' JOIN patients p ON p.clinic_id = v.clinic_id AND p.id = v.patient_id'
            . ' JOIN owners o ON o.clinic_id = p.clinic_id AND o.id = p.owner_id'
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY v.next_due_on ASC, o.full_name ASC, p.name ASC',
            $params
        );
    }

    /**
     * The latest call for each animal+vaccine, keyed "patientId|vaccineName".
     * @return array<string,array<string,mixed>>
     */
    public function lastContacts(int $clinicId): array
    {
        $rows = $this->db->all(
            'SELECT f.patient_id, f.vaccine_name, f.outcome, f.contacted_at, f.note, u.display_name'
            . ' FROM vaccination_followups f'
            . ' JOIN users u ON u.clinic_id = f.clinic_id AND u.id = f.contacted_by'
            . ' WHERE f.clinic_id = ? ORDER BY f.contacted_at DESC, f.id DESC',
            [$clinicId]
        );
        $out = [];
        foreach ($rows as $r) {
            $key = (int)$r['patient_id'] . '|' . (string)$r['vaccine_name'];
            if (!isset($out[$key])) {
                $out[$key] = $r;
            }
        }
        return $out;
    }

    /** The due row a POST refers to, or null when that vaccine is no longer due in this clinic. */
    public function dueItem(int $clinicId, int $patientId, string $cutoff, string $vaccine): ?array
    {
        foreach ($this->due($clinicId, $cutoff) as $row) {
            if ((int)$row['patient_id'] === $patientId && (string)$row['vaccine_name'] === $vaccine) {
                return $row;
            }
        }
        return null;
    }

    /** One row per call attempt: who, when, what came of it. Append-only, never updated. */
    public function recordContact(int $clinicId, array $item, string $outcome, ?string $note, int $userId): int
    {
        if (!in_array($outcome, self::OUTCOMES, true)) {
            throw new \InvalidArgumentException('Unknown follow-up outcome');
        }
        $ts = Clock::ts();
        return $this->db->insert('vaccination_followups', [
            'clinic_id' => $clinicId,
            'patient_id' => (int)$item['patient_id'],
            'vaccination_id' => (int)$item['vaccination_id'],
            'vaccine_name' => (string)$item['vaccine_name'],
            'due_on' => (string)$item['next_due_on'],
            'contacted_by' => $userId,
            'contacted_at' => $ts,
            'outcome' => $outcome,
            'note' => $note,
            'created_at' => $ts,
            'updated_at' => $ts,
        ]);
    }

    /** @return list<array<string,mixed>> every call recorded for one animal+vaccine, newest first */
    public function history(int $clinicId, int $patientId, string $vaccine): array
    {
        return $this->db->all(
            'SELECT f.*, u.display_name FROM vaccination_followups f'
            . ' JOIN users u ON u.clinic_id = f.clinic_id AND u.id = f.contacted_by'
            . ' WHERE f.clinic_id = ? AND f.patient_id = ? AND f.vaccine_name = ?'
            . ' ORDER BY f.contacted_at DESC, f.id DESC',
            [$clinicId, $patientId, $vaccine]
        );
    }
}
