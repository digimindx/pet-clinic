<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Clock;
use Clinic\Core\Db;

/**
 * patients = الحيوانات. Always read through their owner: an animal without an owner is not shown,
 * and every statement carries clinic_id.
 */
final class Patients
{
    private const SELECT =
        'SELECT p.id, p.owner_id, p.name, p.species_id, p.breed_id, p.breed_text, p.sex, p.color, p.coat_type_id,'
        . ' p.birth_date, p.birth_date_approx, p.microchip_no, p.microchip_registry_id, p.temperament, p.neutered,'
        . ' p.deceased_on, p.notes, p.created_at,'
        . ' s.name_ar AS species_ar, s.name_en AS species_en,'
        . ' b.name_ar AS breed_ar, b.name_en AS breed_en,'
        . ' c.name_ar AS coat_ar,'
        . ' m.name_ar AS registry_ar'
        . ' FROM patients p'
        . ' JOIN species s ON s.clinic_id = p.clinic_id AND s.id = p.species_id'
        . ' LEFT JOIN breeds b ON b.clinic_id = p.clinic_id AND b.id = p.breed_id'
        . ' LEFT JOIN coat_types c ON c.clinic_id = p.clinic_id AND c.id = p.coat_type_id'
        . ' LEFT JOIN microchip_registries m ON m.clinic_id = p.clinic_id AND m.id = p.microchip_registry_id';

    public function __construct(private Db $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function forOwner(int $clinicId, int $ownerId): array
    {
        return $this->db->all(
            self::SELECT . ' WHERE p.clinic_id = ? AND p.owner_id = ? AND p.deleted_at IS NULL'
            . ' ORDER BY p.deceased_on IS NOT NULL ASC, p.name ASC, p.id ASC',
            [$clinicId, $ownerId]
        );
    }

    /**
     * What the booking form needs from a client's animals: id, name and species, so «لونا · كلب» is
     * distinguishable from «لونا · قطة». No notes, no birth date, no visit history: the person booking
     * an appointment may be reception.
     * @return list<array{id:int,name:string,species:string}>
     */
    public function forPicker(int $clinicId, int $ownerId): array
    {
        $rows = $this->db->all(
            'SELECT p.id, p.name, s.name_ar AS species'
            . ' FROM patients p'
            . ' JOIN species s ON s.clinic_id = p.clinic_id AND s.id = p.species_id'
            . ' WHERE p.clinic_id = ? AND p.owner_id = ? AND p.deleted_at IS NULL'
            . ' ORDER BY p.name ASC, p.id ASC',
            [$clinicId, $ownerId]
        );
        return array_map(static fn (array $r): array => [
            'id' => (int)$r['id'],
            'name' => (string)$r['name'],
            'species' => (string)$r['species'],
        ], $rows);
    }

    /** @return array<string,mixed>|null */
    public function find(int $clinicId, int $id): ?array
    {
        return $this->db->one(
            self::SELECT . ' WHERE p.clinic_id = ? AND p.id = ? AND p.deleted_at IS NULL',
            [$clinicId, $id]
        );
    }

    /** Microchip numbers are unique per clinic when set. */
    public function microchipTaken(int $clinicId, string $microchip, ?int $exceptId = null): bool
    {
        $sql = 'SELECT 1 FROM patients WHERE clinic_id = ? AND microchip_no = ? AND deleted_at IS NULL';
        $params = [$clinicId, $microchip];
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $exceptId;
        }
        return $this->db->value($sql, $params) !== null;
    }

    /** @param array<string,mixed> $data @return int the new patient id */
    public function create(int $clinicId, int $ownerId, array $data, int $userId): int
    {
        $ts = Clock::ts();
        return $this->db->insert('patients', $data + [
            'clinic_id' => $clinicId,
            'owner_id' => $ownerId,
            'created_at' => $ts,
            'updated_at' => $ts,
            'created_by' => $userId,
        ]);
    }

    /** @param array<string,mixed> $set @return int rows changed (0 = nothing differed) */
    public function update(int $clinicId, int $id, array $set): int
    {
        $set['updated_at'] = Clock::ts();
        return $this->db->update('patients', $set, ['clinic_id' => $clinicId, 'id' => $id]);
    }
}
