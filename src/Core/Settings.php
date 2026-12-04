<?php
declare(strict_types=1);

namespace Clinic\Core;

/** Per-clinic key/value rows from the settings table (read-only here). */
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
}
