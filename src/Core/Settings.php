<?php
declare(strict_types=1);

namespace Clinic\Core;

/** Per-clinic key/value rows from the settings table. */
final class Settings
{
    public function __construct(private Db $db)
    {
    }

    public function get(int $clinicId, string $key, ?string $default = null): ?string
    {
        $v = $this->db->value('SELECT setting_value FROM settings WHERE clinic_id = ? AND setting_key = ?', [$clinicId, $key]);
        return $v === null ? $default : (string)$v;
    }

    /** Insert or replace one key for this clinic. The unique (clinic_id, setting_key) index makes it one row. */
    public function set(int $clinicId, string $key, ?string $value, ?int $userId = null): void
    {
        $ts = \Clinic\Core\Clock::ts();
        $id = $this->db->value('SELECT id FROM settings WHERE clinic_id = ? AND setting_key = ?', [$clinicId, $key]);
        if ($id === null) {
            $this->db->insert('settings', [
                'clinic_id' => $clinicId,
                'setting_key' => $key,
                'setting_value' => $value,
                'created_at' => $ts,
                'updated_at' => $ts,
                'created_by' => $userId,
            ]);
            return;
        }
        $this->db->update('settings', ['setting_value' => $value, 'updated_at' => $ts], ['clinic_id' => $clinicId, 'id' => (int)$id]);
    }
}
