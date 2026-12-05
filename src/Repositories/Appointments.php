<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Clock;
use Clinic\Core\Db;
use DateTimeImmutable;
use DateTimeZone;

/**
 * المواعيد.
 *
 * Times are stored in UTC like every other timestamp; the clinic's timezone is passed in and only used to turn a
 * calendar day into a UTC range, so «مواعيد اليوم» is the clinic's day and not the server's.
 *
 * No clinical column is read here on purpose: a secretary books appointments and must not see symptoms,
 * diagnosis or treatment. The rows carry the client, the animal's name, the time, the doctor and the status only.
 */
final class Appointments
{
    public const STATUSES = ['booked', 'arrived', 'done', 'cancelled', 'no_show'];
    public const LABELS = [
        'booked' => 'محجوز',
        'arrived' => 'وصل',
        'done' => 'خلص',
        'cancelled' => 'ملغي',
        'no_show' => 'مجاش',
    ];

    public function __construct(private Db $db)
    {
    }

    /** @return array{0:string,1:string} [start, end) of one clinic day, as UTC 'Y-m-d H:i:s' strings */
    public function dayRange(string $day, string $tz): array
    {
        $start = new DateTimeImmutable($day . ' 00:00:00', new DateTimeZone($tz));
        return [
            $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $start->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Appointments starting inside [from, to), oldest first.
     * @return list<array<string,mixed>>
     */
    public function between(int $clinicId, string $fromUtc, string $toUtc): array
    {
        return $this->db->all(
            'SELECT a.id, a.starts_at, a.duration_min, a.reason, a.status, a.patient_id, a.owner_id, a.vet_user_id,'
            . ' o.full_name AS owner_name, o.phone_mobile, o.status AS owner_status,'
            . ' p.name AS patient_name, u.display_name AS vet_name'
            . ' FROM appointments a'
            . ' JOIN owners o ON o.clinic_id = a.clinic_id AND o.id = a.owner_id'
            . ' LEFT JOIN patients p ON p.clinic_id = a.clinic_id AND p.id = a.patient_id'
            . ' LEFT JOIN users u ON u.clinic_id = a.clinic_id AND u.id = a.vet_user_id'
            . ' WHERE a.clinic_id = ? AND a.starts_at >= ? AND a.starts_at < ?'
            . ' ORDER BY a.starts_at ASC, a.id ASC',
            [$clinicId, $fromUtc, $toUtc]
        );
    }

    /**
     * How many appointments start on each clinic day of a range, keyed 'Y-m-d'.
     * @return array<string,int>
     */
    public function countsByDay(int $clinicId, string $fromUtc, string $toUtc, string $tz): array
    {
        $out = [];
        $tzObj = new DateTimeZone($tz);
        foreach ($this->db->all(
            'SELECT starts_at FROM appointments WHERE clinic_id = ? AND starts_at >= ? AND starts_at < ?',
            [$clinicId, $fromUtc, $toUtc]
        ) as $r) {
            $key = (new DateTimeImmutable((string)$r['starts_at'], new DateTimeZone('UTC')))
                ->setTimezone($tzObj)->format('Y-m-d');
            $out[$key] = ($out[$key] ?? 0) + 1;
        }
        return $out;
    }

    public function countBetween(int $clinicId, string $fromUtc, string $toUtc): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND starts_at >= ? AND starts_at < ?',
            [$clinicId, $fromUtc, $toUtc]
        );
    }

    /** @return array<string,mixed>|null */
    public function find(int $clinicId, int $id): ?array
    {
        return $this->db->one(
            'SELECT a.*, o.full_name AS owner_name, o.phone_mobile, p.name AS patient_name, u.display_name AS vet_name'
            . ' FROM appointments a'
            . ' JOIN owners o ON o.clinic_id = a.clinic_id AND o.id = a.owner_id'
            . ' LEFT JOIN patients p ON p.clinic_id = a.clinic_id AND p.id = a.patient_id'
            . ' LEFT JOIN users u ON u.clinic_id = a.clinic_id AND u.id = a.vet_user_id'
            . ' WHERE a.clinic_id = ? AND a.id = ?',
            [$clinicId, $id]
        );
    }

    /**
     * True when that doctor already has an appointment overlapping [$startsUtc, $startsUtc + duration).
     * Two appointments for the same doctor at the same time are refused, as the clinic asked.
     * The interval arithmetic is written per engine: no single expression works on SQLite, MySQL and PostgreSQL.
     */
    public function clash(int $clinicId, ?int $vetUserId, string $startsUtc, int $durationMin, ?int $exceptId = null): bool
    {
        if ($vetUserId === null) {
            return false;
        }
        $start = new DateTimeImmutable($startsUtc, new DateTimeZone('UTC'));
        $end = $start->modify('+' . $durationMin . ' minutes');
        if ($this->db->driver === 'mysql') {
            $ends = 'DATE_ADD(starts_at, INTERVAL duration_min MINUTE)';
        } elseif ($this->db->driver === 'pgsql') {
            $ends = "starts_at + (duration_min * INTERVAL '1 minute')";
        } else {
            $ends = "datetime(starts_at, '+' || duration_min || ' minutes')";
        }
        $sql = 'SELECT COUNT(*) FROM appointments WHERE clinic_id = ? AND vet_user_id = ?'
            . " AND status <> 'cancelled' AND starts_at < ? AND " . $ends . ' > ?';
        $params = [$clinicId, $vetUserId, $end->format('Y-m-d H:i:s'), $start->format('Y-m-d H:i:s')];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return (int)$this->db->value($sql, $params) > 0;
    }

    /** @param array<string,mixed> $data @return int the new appointment id */
    public function create(int $clinicId, array $data, int $userId): int
    {
        $ts = Clock::ts();
        return $this->db->insert('appointments', $data + [
            'clinic_id' => $clinicId,
            'status' => 'booked',
            'created_at' => $ts,
            'updated_at' => $ts,
            'created_by' => $userId,
        ]);
    }

    /** Move one appointment through booked → arrived → done, or cancel it. There is no delete. */
    public function setStatus(int $clinicId, int $id, string $status): int
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown appointment status');
        }
        return $this->db->update('appointments', ['status' => $status, 'updated_at' => Clock::ts()], [
            'clinic_id' => $clinicId,
            'id' => $id,
        ]);
    }

    /**
     * The doctors a secretary can put on an appointment: anyone who may write a visit.
     * @return list<array<string,mixed>>
     */
    public function doctors(int $clinicId): array
    {
        return $this->db->all(
            'SELECT DISTINCT u.id, u.display_name FROM users u'
            . ' JOIN user_roles ur ON ur.clinic_id = u.clinic_id AND ur.user_id = u.id'
            . ' JOIN role_permissions rp ON rp.clinic_id = ur.clinic_id AND rp.role_id = ur.role_id'
            . ' JOIN permissions p ON p.id = rp.permission_id'
            . ' WHERE u.clinic_id = ? AND u.active = 1 AND u.deleted_at IS NULL AND p.code = ?'
            . ' ORDER BY u.display_name ASC',
            [$clinicId, 'visit.write']
        );
    }
}
