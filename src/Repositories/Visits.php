<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Db;

/**
 * visits: the list the client page shows, and everything one examination is made of
 * (الوصفة، المرفقات، الـ addenda، التحصينات، وحقول النوع).
 *
 * The clinical text columns (symptoms_enc, exam_enc, diagnosis_enc, treatment_enc, notes_enc, extras_enc)
 * are never selected here: the visits controller owns the key and the visit.read_clinical check.
 */
final class Visits
{
    public function __construct(private Db $db)
    {
    }

    /**
     * Last N visits per animal, newest first. $vetId limits the list to one doctor's examinations.
     * @param list<int|string> $patientIds
     * @return array<int,list<array<string,mixed>>> patient_id => rows
     */
    public function recentByPatient(int $clinicId, array $patientIds, int $perPatient = 5, ?int $vetId = null): array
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
        $vetSql = $vetId === null ? '' : ' AND v.vet_user_id = ?';
        $args = [$clinicId];
        if ($vetId !== null) {
            $args[] = $vetId;
        }
        $args = array_merge($args, array_values($ids));
        // ROW_NUMBER() exists in MySQL 8, PostgreSQL and the SQLite PHP ships with (3.25+).
        $rows = $this->db->all(
            'SELECT t.id, t.patient_id, t.visit_at, t.weight_g, t.status, t.closed_at, t.vet_name FROM ('
            . ' SELECT v.id, v.patient_id, v.visit_at, v.weight_g, v.status, v.closed_at,'
            . ' u.display_name AS vet_name,'
            . ' ROW_NUMBER() OVER (PARTITION BY v.patient_id ORDER BY v.visit_at DESC, v.id DESC) AS rn'
            . ' FROM visits v'
            . ' LEFT JOIN users u ON u.clinic_id = v.clinic_id AND u.id = v.vet_user_id'
            . ' WHERE v.clinic_id = ?' . $vetSql . ' AND v.patient_id IN (' . $ph . ')'
            . ') t WHERE t.rn <= ' . $perPatient
            . ' ORDER BY t.patient_id ASC, t.visit_at DESC, t.id DESC',
            $args
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['patient_id']][] = $r;
        }
        return $out;
    }

    /** All visits of every animal this client owns, for the "last visit" line and the pager count. */
    public function countForOwner(int $clinicId, int $ownerId, ?int $vetId = null): int
    {
        $vetSql = $vetId === null ? '' : ' AND v.vet_user_id = ?';
        $args = [$clinicId, $ownerId];
        if ($vetId !== null) {
            $args[] = $vetId;
        }
        return (int)$this->db->value(
            'SELECT COUNT(*) FROM visits v JOIN patients p ON p.clinic_id = v.clinic_id AND p.id = v.patient_id'
            . ' WHERE v.clinic_id = ? AND p.owner_id = ? AND p.deleted_at IS NULL' . $vetSql,
            $args
        );
    }

    /**
     * الوصفة: صف لكل دواء، بالترتيب اللي الطبيب كتبه.
     * @return list<array<string,mixed>>
     */
    public function medications(int $clinicId, int $visitId): array
    {
        return $this->db->all(
            'SELECT id, drug_name, dose, route, frequency, duration, qty, injected_in_clinic, instructions'
            . ' FROM visit_medications WHERE clinic_id = ? AND visit_id = ? ORDER BY sort_order, id',
            [$clinicId, $visitId]
        );
    }

    /**
     * مرفقات الفحص (أشعة/صور/مستندات): البيانات بس — الملف نفسه مشفّر في storage/attachments.
     * @return list<array<string,mixed>>
     */
    public function attachments(int $clinicId, int $visitId): array
    {
        return $this->db->all(
            'SELECT a.id, a.kind, a.filename, a.mime, a.byte_size, a.note, a.created_at, u.display_name AS by_name'
            . ' FROM visit_attachments a'
            . ' LEFT JOIN users u ON u.clinic_id = a.clinic_id AND u.id = a.created_by'
            . ' WHERE a.clinic_id = ? AND a.visit_id = ? ORDER BY a.id',
            [$clinicId, $visitId]
        );
    }

    /**
     * الإضافات بعد الإغلاق: مؤرخة وباسم كاتبها، ومش بتعدل النص الأصلي.
     * @return list<array<string,mixed>>
     */
    public function addenda(int $clinicId, int $visitId): array
    {
        return $this->db->all(
            'SELECT a.id, a.note_enc, a.created_at, u.display_name AS by_name'
            . ' FROM visit_addenda a'
            . ' LEFT JOIN users u ON u.clinic_id = a.clinic_id AND u.id = a.created_by'
            . ' WHERE a.clinic_id = ? AND a.visit_id = ? ORDER BY a.id',
            [$clinicId, $visitId]
        );
    }

    /**
     * التحصينات اللي اتسجلت في الفحص ده.
     * @return list<array<string,mixed>>
     */
    public function vaccinations(int $clinicId, int $visitId): array
    {
        return $this->db->all(
            'SELECT id, vaccine_name, given_on, next_due_on FROM vaccinations'
            . ' WHERE clinic_id = ? AND visit_id = ? ORDER BY id',
            [$clinicId, $visitId]
        );
    }

    /**
     * حقول الفحص الزيادة لنوع الحيوان (كلب/قط/طائر...).
     * @return list<array<string,mixed>>
     */
    public function speciesFields(int $clinicId, string $speciesCode): array
    {
        if ($speciesCode === '') {
            return [];
        }
        return $this->db->all(
            'SELECT code, label_ar, kind, unit, options FROM species_exam_fields'
            . ' WHERE clinic_id = ? AND species_code = ? ORDER BY sort_order, id',
            [$clinicId, $speciesCode]
        );
    }
}
