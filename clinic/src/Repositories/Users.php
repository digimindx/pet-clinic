<?php
declare(strict_types=1);

namespace Clinic\Repositories;

use Clinic\Core\Clock;
use Clinic\Core\Db;

/**
 * Users, roles and role permissions. Everything is scoped to one clinic.
 *
 * The permission check itself lives in Core\Gate (user_roles -> role_permissions -> permissions), and this class
 * only reads and writes the same tables. If a per-user permission layer is ever added, it goes into Gate::load()
 * and nothing here has to change.
 *
 * This UI gives a user exactly one role (the schema allows several): setRole() replaces the whole set.
 */
final class Users
{
    /** The role that cannot be removed from the last active holder: the clinic owner's account. */
    public const OWNER_ROLE = 'admin';
    /** The one permission that opens the users and roles screens. */
    public const MANAGE_PERMISSION = 'user.manage';

    public function __construct(private Db $db)
    {
    }

    /** @return list<array<string,mixed>> every user of the clinic, active first, with their role */
    public function all(int $clinicId): array
    {
        return $this->db->all(
            'SELECT u.id, u.username, u.display_name, u.email, u.active, u.last_login_at, u.must_change_password, u.created_at,'
            . ' (SELECT r.id FROM user_roles ur JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id'
            . '   WHERE ur.clinic_id = u.clinic_id AND ur.user_id = u.id ORDER BY r.id LIMIT 1) AS role_id,'
            . ' (SELECT r.name_ar FROM user_roles ur JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id'
            . '   WHERE ur.clinic_id = u.clinic_id AND ur.user_id = u.id ORDER BY r.id LIMIT 1) AS role_name'
            . ' FROM users u WHERE u.clinic_id = ? AND u.deleted_at IS NULL'
            . ' ORDER BY u.active DESC, u.display_name ASC',
            [$clinicId]
        );
    }

    /** @return array<string,mixed>|null one user, only if it belongs to this clinic */
    public function find(int $clinicId, int $id): ?array
    {
        return $this->db->one(
            'SELECT u.id, u.username, u.display_name, u.email, u.active, u.last_login_at, u.must_change_password, u.created_at,'
            . ' (SELECT r.id FROM user_roles ur JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id'
            . '   WHERE ur.clinic_id = u.clinic_id AND ur.user_id = u.id ORDER BY r.id LIMIT 1) AS role_id'
            . ' FROM users u WHERE u.clinic_id = ? AND u.id = ? AND u.deleted_at IS NULL',
            [$clinicId, $id]
        );
    }

    public function usernameTaken(int $clinicId, string $username, ?int $exceptId = null): bool
    {
        return $this->db->value(
            'SELECT 1 FROM users WHERE clinic_id = ? AND username = ? AND deleted_at IS NULL AND id <> ?',
            [$clinicId, $username, $exceptId ?? 0]
        ) !== null;
    }

    public function emailTaken(int $clinicId, string $email, ?int $exceptId = null): bool
    {
        return $this->db->value(
            'SELECT 1 FROM users WHERE clinic_id = ? AND email = ? AND deleted_at IS NULL AND id <> ?',
            [$clinicId, $email, $exceptId ?? 0]
        ) !== null;
    }

    /**
     * @param array{username:string,display_name:string,email:?string,password_hash:string,must_change_password:int} $data
     * @param list<int> $roleIds
     */
    public function create(int $clinicId, array $data, array $roleIds, int $by): int
    {
        return (int)$this->db->transaction(function (Db $d) use ($clinicId, $data, $roleIds, $by): int {
            $id = $d->insert('users', [
                'clinic_id' => $clinicId,
                'username' => $data['username'],
                'display_name' => $data['display_name'],
                'email' => $data['email'],
                'password_hash' => $data['password_hash'],
                'must_change_password' => $data['must_change_password'],
                'created_by' => $by,
            ]);
            foreach ($roleIds as $roleId) {
                $d->insert('user_roles', ['clinic_id' => $clinicId, 'user_id' => $id, 'role_id' => $roleId]);
            }
            return $id;
        });
    }

    /** @param array<string,mixed> $data display_name, email, active */
    public function update(int $clinicId, int $id, array $data): int
    {
        return $this->db->update('users', $data + ['updated_at' => Clock::ts()], ['clinic_id' => $clinicId, 'id' => $id]);
    }

    /** Replace the user's roles with exactly this one. */
    public function setRole(int $clinicId, int $userId, int $roleId): void
    {
        $this->db->transaction(function (Db $d) use ($clinicId, $userId, $roleId): void {
            $d->run('DELETE FROM user_roles WHERE clinic_id = ? AND user_id = ?', [$clinicId, $userId]);
            $d->insert('user_roles', ['clinic_id' => $clinicId, 'user_id' => $userId, 'role_id' => $roleId]);
        });
    }

    /**
     * Set a new password and end that user's open sessions: Auth::user() compares password_changed_at with the
     * value stored in the session, so bumping it logs them out everywhere.
     */
    public function setPassword(int $clinicId, int $userId, string $hash, bool $mustChange): void
    {
        $this->db->update('users', [
            'password_hash' => $hash,
            'password_changed_at' => Clock::ts(),
            'must_change_password' => $mustChange ? 1 : 0,
            'failed_count' => 0,
            'locked_until' => null,
            'updated_at' => Clock::ts(),
        ], ['clinic_id' => $clinicId, 'id' => $userId]);
    }

    public function setActive(int $clinicId, int $userId, bool $active): void
    {
        $this->update($clinicId, $userId, ['active' => $active ? 1 : 0]);
    }

    /** Does this user hold the owner role (admin)? */
    public function isOwner(int $clinicId, int $userId): bool
    {
        return $this->db->value(
            'SELECT 1 FROM user_roles ur JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id'
            . ' WHERE ur.clinic_id = ? AND ur.user_id = ? AND r.code = ?',
            [$clinicId, $userId, self::OWNER_ROLE]
        ) !== null;
    }

    /** How many active users hold the owner role: never allowed to reach zero. */
    public function activeOwners(int $clinicId): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(DISTINCT u.id) FROM users u'
            . ' JOIN user_roles ur ON ur.clinic_id = u.clinic_id AND ur.user_id = u.id'
            . ' JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id'
            . ' WHERE u.clinic_id = ? AND u.deleted_at IS NULL AND u.active = 1 AND r.code = ?',
            [$clinicId, self::OWNER_ROLE]
        );
    }

    /** @return list<array<string,mixed>> the clinic's roles, owner role first */
    public function roles(int $clinicId): array
    {
        return $this->db->all(
            'SELECT id, code, name_ar, name_en, is_system FROM roles WHERE clinic_id = ?'
            . ' ORDER BY CASE code WHEN ? THEN 0 ELSE 1 END, id ASC',
            [$clinicId, self::OWNER_ROLE]
        );
    }

    /** @return array<string,mixed>|null a role of this clinic */
    public function role(int $clinicId, int $roleId): ?array
    {
        return $this->db->one('SELECT id, code, name_ar, name_en FROM roles WHERE clinic_id = ? AND id = ?', [$clinicId, $roleId]);
    }

    /** @return array<int,int> role id => how many users hold it */
    public function userCounts(int $clinicId): array
    {
        $rows = $this->db->all(
            'SELECT ur.role_id, COUNT(*) AS n FROM user_roles ur'
            . ' JOIN users u ON u.clinic_id = ur.clinic_id AND u.id = ur.user_id'
            . ' WHERE ur.clinic_id = ? AND u.deleted_at IS NULL GROUP BY ur.role_id',
            [$clinicId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['role_id']] = (int)$r['n'];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> every permission in the catalogue (global, not per clinic) */
    public function permissions(): array
    {
        return $this->db->all('SELECT id, code, description_ar, description_en FROM permissions ORDER BY id ASC');
    }

    public function permissionId(string $code): ?int
    {
        $v = $this->db->value('SELECT id FROM permissions WHERE code = ?', [$code]);
        return $v === null ? null : (int)$v;
    }

    /** @return list<int> permission ids granted to a role */
    public function rolePermissions(int $clinicId, int $roleId): array
    {
        $rows = $this->db->all(
            'SELECT rp.permission_id FROM role_permissions rp WHERE rp.clinic_id = ? AND rp.role_id = ? ORDER BY rp.permission_id',
            [$clinicId, $roleId]
        );
        return array_map(static fn(array $r): int => (int)$r['permission_id'], $rows);
    }

    /** @param list<int> $permissionIds */
    public function saveRolePermissions(int $clinicId, int $roleId, array $permissionIds): void
    {
        $this->db->transaction(function (Db $d) use ($clinicId, $roleId, $permissionIds): void {
            $d->run('DELETE FROM role_permissions WHERE clinic_id = ? AND role_id = ?', [$clinicId, $roleId]);
            foreach ($permissionIds as $pid) {
                $d->insert('role_permissions', ['clinic_id' => $clinicId, 'role_id' => $roleId, 'permission_id' => $pid]);
            }
        });
    }

    /**
     * After removing user.manage from $roleId, would any active user still hold it through another role?
     * Used to stop the last administrator from locking everyone out of the users screen.
     */
    public function otherUsersWithManage(int $clinicId, int $roleId): int
    {
        return (int)$this->db->value(
            'SELECT COUNT(DISTINCT u.id) FROM users u'
            . ' JOIN user_roles ur ON ur.clinic_id = u.clinic_id AND ur.user_id = u.id'
            . ' JOIN role_permissions rp ON rp.clinic_id = ur.clinic_id AND rp.role_id = ur.role_id'
            . ' JOIN permissions p ON p.id = rp.permission_id'
            . ' WHERE u.clinic_id = ? AND u.deleted_at IS NULL AND u.active = 1'
            . '   AND p.code = ? AND ur.role_id <> ?',
            [$clinicId, self::MANAGE_PERMISSION, $roleId]
        );
    }
}
