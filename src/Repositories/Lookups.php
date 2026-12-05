<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Db;

/**
 * The small reference tables the animal form needs: species, breeds, coat types, microchip registries.
 * The table name is never taken from input: exists() only accepts these four names.
 */
final class Lookups
{
    private const TABLES = ['species', 'breeds', 'coat_types', 'microchip_registries'];

    public function __construct(private Db $db)
    {
    }

    /** @return list<array<string,mixed>> */
    public function species(int $clinicId): array
    {
        return $this->db->all(
            'SELECT id, code, name_ar, name_en FROM species WHERE clinic_id = ? AND active = 1 ORDER BY sort_order ASC, name_ar ASC',
            [$clinicId]
        );
    }

    /** @return list<array<string,mixed>> every active breed, with its species so the form can group them */
    public function breeds(int $clinicId): array
    {
        return $this->db->all(
            'SELECT b.id, b.species_id, b.name_ar, b.name_en FROM breeds b'
            . ' WHERE b.clinic_id = ? AND b.active = 1 ORDER BY b.name_ar ASC',
            [$clinicId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function coatTypes(int $clinicId): array
    {
        return $this->db->all(
            'SELECT id, name_ar, name_en FROM coat_types WHERE clinic_id = ? AND active = 1 ORDER BY sort_order ASC, name_ar ASC',
            [$clinicId]
        );
    }

    /** @return list<array<string,mixed>> */
    public function microchipRegistries(int $clinicId): array
    {
        return $this->db->all(
            'SELECT id, name_ar, name_en FROM microchip_registries WHERE clinic_id = ? AND active = 1 ORDER BY sort_order ASC, name_ar ASC',
            [$clinicId]
        );
    }

    /** The species a breed belongs to, or null when the breed is not this clinic's. */
    public function breedSpecies(int $clinicId, int $breedId): ?int
    {
        $v = $this->db->value('SELECT species_id FROM breeds WHERE clinic_id = ? AND id = ?', [$clinicId, $breedId]);
        return $v === null ? null : (int)$v;
    }

    /** Does this id exist in this clinic's table? Used before saving a foreign key that came from a form. */
    public function exists(string $table, int $clinicId, int $id): bool
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new \InvalidArgumentException('Unknown lookup table');
        }
        return $this->db->value('SELECT 1 FROM ' . $table . ' WHERE clinic_id = ? AND id = ?', [$clinicId, $id]) !== null;
    }
}
