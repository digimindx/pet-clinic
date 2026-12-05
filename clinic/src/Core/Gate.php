<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * RBAC against the seeded tables: user_roles -> role_permissions -> permissions. Default deny:
 * can() is true only if the permission code is granted through one of the user's roles in THEIR clinic.
 * Loaded lazily, once per request, so a role change takes effect on the next click.
 */
final class Gate
{
    /** @var array<string,true>|null */
    private ?array $perms = null;
    /** @var list<string>|null */
    private ?array $roles = null;

    public function __construct(private Db $db, private int $clinicId, private int $userId)
    {
    }

    private function load(): void
    {
        $rows = $this->db->all(
            'SELECT r.code AS role_code, p.code AS perm_code
               FROM user_roles ur
               JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id
               LEFT JOIN role_permissions rp ON rp.clinic_id = ur.clinic_id AND rp.role_id = ur.role_id
               LEFT JOIN permissions p ON p.id = rp.permission_id
              WHERE ur.clinic_id = ? AND ur.user_id = ?',
            [$this->clinicId, $this->userId]
        );
        $this->perms = [];
        $this->roles = [];
        foreach ($rows as $r) {
            $this->roles[(string)$r['role_code']] = (string)$r['role_code'];
            if ($r['perm_code'] !== null) {
                $this->perms[(string)$r['perm_code']] = true;
            }
        }
        $this->roles = array_values($this->roles);
    }

    /** True if the user holds ANY of the given permission codes. No codes given = false. */
    public function can(string ...$codes): bool
    {
        if ($this->perms === null) {
            $this->load();
        }
        foreach ($codes as $c) {
            if (isset($this->perms[$c])) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> role codes */
    public function roles(): array
    {
        if ($this->roles === null) {
            $this->load();
        }
        return $this->roles;
    }
}
