<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Db;

/**
 * visits, read side only. The client page shows the visit LIST (date, weight, vet, status), which is what
 * the schema calls visit.read: "View visit list (no clinical text)". The clinical columns (symptoms_enc,
 * diagnosis_enc, treatment_enc, notes_enc) are deliberately not selected here: they are encrypted at rest
 * and belong to the visits module, which owns the key and the visit.read_clinical check.
 */
final class Visits
{
    public function __construct(private Db $db)
    {
    }

    /**
     * Last N visits per animal, newest first.
     * @param list<int|string> $patientIds
     * @return array<int,list<array<string,mixed>>> patient_id => rows
     */
    public function recentByPatient(int $clinicId, array $patientIds, int $perPatient = 5): array
    {
        $ids = [];
        foreach ($patientIds as $p) {
            $ids[(int)$p] = (int)$p;
        }
        if ($ids === []) {
            return [];
        }
        $perPatient = max(1, min(50, $perPatient));
        $ph = implode(', ', array_fill(0, count($ids), '?'));
        // ROW_NUMBER() exists in MySQL 8, PostgreSQL and the SQLite PHP ships with (3.25+).
        $rows = $this->db->all(
            'SELECT t.id, t.patient_id, t.visit_at, t.weight_g, t.status, t.closed_at, t.vet_name FROM ('
            . ' SELECT v.id, v.patient_id, v.visit_at, v.weight_g, v.status, v.closed_at,'
            . ' u.display_name AS vet_name,'
            . ' ROW_NUMBER() OVER (PARTITION BY v.patient_id ORDER BY v.visit_at DESC, v.id DESC) AS rn'
            . ' FROM visits v'
            . ' LEFT JOIN users u ON u.clinic_id = v.clinic_id AND u.id = v.vet_user_id'
            . ' WHERE v.clinic_id = ? AND v.patient_id IN (' . $ph . ')'
            . ') t WHERE t.rn <= ' . $perPatient
            . ' ORDER BY t.patient_id ASC, t.visit_at DESC, t.id DESC',
            array_merge([$clinicId], array_values($ids))
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['patient_id']][] = $r;
        }
        return $out;
    }

    /** All visits of every animal this client owns, for the "last visit" line and the pager count. */
    public function countForOwner(int $clinicId, int $ownerId): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(*) FROM visits v JOIN patients p ON p.clinic_id = v.clinic_id AND p.id = v.patient_id'
            . ' WHERE v.clinic_id = ? AND p.owner_id = ? AND p.deleted_at IS NULL',
            [$clinicId, $ownerId]
        );
    }
}
