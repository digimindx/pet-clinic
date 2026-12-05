<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Clock;
use Clinic\Core\Db;
use Clinic\Core\Like;

/**
 * owners = العملاء (the person who brings the animal in).
 * Every statement carries clinic_id, so one clinic can never read another clinic's clients.
 * Search covers the name, both phones, the email and the names of the client's animals.
 *
 * A client is never deleted: status is 'active' or 'inactive', and inactive clients stay in the table,
 * stay searchable and stay in every list the clinic can filter or export later.
 */
final class Owners
{
    public const STATUSES = ['active', 'inactive'];

    public function __construct(private Db $db)
    {
    }

    /**
     * @param string $status 'all', 'active' or 'inactive'
     * @return array{rows:list<array<string,mixed>>,total:int} one page plus the total for the pager
     */
    public function search(int $clinicId, string $q, string $status, int $limit, int $offset): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        [$w, $params] = $this->conditions($clinicId, $q);
        if (in_array($status, self::STATUSES, true)) {
            $w .= ' AND o.status = ?';
            $params[] = $status;
        }
        $total = (int)$this->db->value('SELECT COUNT(*) FROM owners o WHERE ' . $w, $params);
        $rows = $this->db->all(
            'SELECT o.id, o.full_name, o.phone_mobile, o.phone_alt, o.email, o.address, o.notes, o.registered_on, o.status,'
            . ' (SELECT COUNT(*) FROM patients p WHERE p.clinic_id = o.clinic_id AND p.owner_id = o.id'
            . '   AND p.deleted_at IS NULL) AS animal_count,'
            . ' (SELECT MAX(v.visit_at) FROM visits v JOIN patients p2'
            . '   ON p2.clinic_id = v.clinic_id AND p2.id = v.patient_id'
            . '   WHERE p2.clinic_id = o.clinic_id AND p2.owner_id = o.id AND p2.deleted_at IS NULL) AS last_visit_at'
            . ' FROM owners o WHERE ' . $w
            . ' ORDER BY o.full_name ASC, o.id ASC LIMIT ' . $limit . ' OFFSET ' . $offset,
            $params
        );
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Every client that matches the filter, for the CSV export. Same WHERE clause as the list, no paging,
     * so an «inactive only» export is exactly what the chip shows.
     * @return list<array<string,mixed>>
     */
    public function allForExport(int $clinicId, string $q, string $status, int $max = 20000): array
    {
        [$w, $params] = $this->conditions($clinicId, $q);
        if (in_array($status, self::STATUSES, true)) {
            $w .= ' AND o.status = ?';
            $params[] = $status;
        }
        return $this->db->all(
            'SELECT o.id, o.full_name, o.phone_mobile, o.phone_alt, o.email, o.address, o.registered_on, o.status,'
            . ' (SELECT COUNT(*) FROM patients p WHERE p.clinic_id = o.clinic_id AND p.owner_id = o.id'
            . '   AND p.deleted_at IS NULL) AS animal_count,'
            . ' (SELECT MAX(v.visit_at) FROM visits v JOIN patients p2'
            . '   ON p2.clinic_id = v.clinic_id AND p2.id = v.patient_id'
            . '   WHERE p2.clinic_id = o.clinic_id AND p2.owner_id = o.id AND p2.deleted_at IS NULL) AS last_visit_at'
            . ' FROM owners o WHERE ' . $w . ' ORDER BY o.full_name ASC, o.id ASC LIMIT ' . max(1, min(50000, $max)),
            $params
        );
    }

    /** @return array{active:int,inactive:int} how many clients are in each state, under the same search */
    public function statusCounts(int $clinicId, string $q): array
    {
        [$w, $params] = $this->conditions($clinicId, $q);
        $out = ['active' => 0, 'inactive' => 0];
        foreach ($this->db->all('SELECT o.status, COUNT(*) AS n FROM owners o WHERE ' . $w . ' GROUP BY o.status', $params) as $r) {
            $out[(string)$r['status']] = (int)$r['n'];
        }
        return $out;
    }

    /**
     * The booking form's type-ahead: the client's id, name, mobile, state and how many animals they have,
     * and nothing else. No note, no visit, no clinical column is read here, because reception runs this
     * lookup and must never be handed clinical data.
     *
     * A name that starts with the typed text comes before a name that merely contains it, so typing «س»
     * puts سامي at the top and منى سعيد (which has a س inside) after it. A mobile number matches too.
     *
     * @return list<array{id:int,full_name:string,phone_mobile:string,status:string,animal_count:int}>
     */
    public function forPicker(int $clinicId, string $q, int $limit = 12): array
    {
        $limit = max(1, min(50, $limit));
        $esc = " ESCAPE '" . Like::ESCAPE . "'";
        $where = ['o.clinic_id = ?', 'o.deleted_at IS NULL'];
        $params = [$clinicId];
        // Plain column order when nothing is typed; a ranked order (which needs two more bound patterns) when it is.
        $order = 'o.full_name ASC, o.id ASC';
        if ($q !== '') {
            $needle = strtolower($q);
            $where[] = '(LOWER(o.full_name) LIKE ?' . $esc . ' OR LOWER(o.phone_mobile) LIKE ?' . $esc . ')';
            array_push($params, Like::contains($needle), Like::contains($needle));
            $order = 'CASE WHEN LOWER(o.full_name) LIKE ?' . $esc . ' THEN 0'
                . ' WHEN LOWER(o.full_name) LIKE ?' . $esc . ' THEN 1 ELSE 2 END, o.full_name ASC, o.id ASC';
            array_push($params, Like::startsWith($needle), Like::contains($needle));
        }
        $rows = $this->db->all(
            'SELECT o.id, o.full_name, o.phone_mobile, o.status,'
            . ' (SELECT COUNT(*) FROM patients p WHERE p.clinic_id = o.clinic_id AND p.owner_id = o.id'
            . '   AND p.deleted_at IS NULL) AS animal_count'
            . ' FROM owners o WHERE ' . implode(' AND ', $where)
            . ' ORDER BY ' . $order . ' LIMIT ' . $limit,
            $params
        );
        return array_map(static fn (array $r): array => [
            'id' => (int)$r['id'],
            'full_name' => (string)$r['full_name'],
            'phone_mobile' => (string)$r['phone_mobile'],
            'status' => (string)$r['status'],
            'animal_count' => (int)$r['animal_count'],
        ], $rows);
    }

    /** @return array<string,mixed>|null */
    public function find(int $clinicId, int $id): ?array
    {
        return $this->db->one(
            'SELECT id, full_name, phone_mobile, phone_alt, email, address, notes, registered_on, status, created_at'
            . ' FROM owners WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL',
            [$clinicId, $id]
        );
    }

    /** Email is unique per clinic when set; ignore $exceptId when editing that same client. */
    public function emailTaken(int $clinicId, string $email, ?int $exceptId = null): bool
    {
        $sql = 'SELECT 1 FROM owners WHERE clinic_id = ? AND email = ? AND deleted_at IS NULL';
        $params = [$clinicId, $email];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return $this->db->value($sql, $params) !== null;
    }

    /** @param array<string,mixed> $data @return int the new owner id */
    public function create(int $clinicId, array $data, int $userId, string $registeredOn): int
    {
        $ts = Clock::ts();
        return $this->db->insert('owners', $data + [
            'clinic_id' => $clinicId,
            'registered_on' => $registeredOn,
            'status' => 'active',
            'created_at' => $ts,
            'updated_at' => $ts,
            'created_by' => $userId,
        ]);
    }

    /** @param array<string,mixed> $set @return int rows changed (0 = nothing differed) */
    public function update(int $clinicId, int $id, array $set): int
    {
        $set['updated_at'] = Clock::ts();
        return $this->db->update('owners', $set, ['clinic_id' => $clinicId, 'id' => $id]);
    }

    /** Mark a client active or inactive. There is no delete anywhere in this app. */
    public function setStatus(int $clinicId, int $id, string $status): int
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown client status');
        }
        return $this->update($clinicId, $id, ['status' => $status]);
    }

    /** @return array{0:string,1:list<mixed>} the WHERE clause shared by the list and the counters */
    private function conditions(int $clinicId, string $q): array
    {
        $where = ['o.clinic_id = ?', 'o.deleted_at IS NULL'];
        $params = [$clinicId];
        if ($q !== '') {
            $esc = " ESCAPE '" . Like::ESCAPE . "'";
            // LOWER() on both sides so the search behaves the same on MySQL (accent/case-insensitive by default),
            // SQLite (case-insensitive for ASCII) and PostgreSQL (case-SENSITIVE LIKE). Arabic has no case.
            $where[] = '(LOWER(o.full_name) LIKE ?' . $esc . ' OR LOWER(o.phone_mobile) LIKE ?' . $esc
                . ' OR LOWER(o.phone_alt) LIKE ?' . $esc . ' OR LOWER(o.email) LIKE ?' . $esc
                . ' OR EXISTS (SELECT 1 FROM patients p WHERE p.clinic_id = o.clinic_id AND p.owner_id = o.id'
                . ' AND p.deleted_at IS NULL AND LOWER(p.name) LIKE ?' . $esc . '))';
            $like = Like::contains(strtolower($q));
            array_push($params, $like, $like, $like, $like, $like);
        }
        return [implode(' AND ', $where), $params];
    }
}
