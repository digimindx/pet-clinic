<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;

/** Values every logged-in page needs (clinic name, user name, role label). One query for the role. */
final class Layout
{
    /** @return array<string,mixed> */
    public static function vars(Db $db, Auth $auth): array
    {
        $u = Context::$user ?? [];
        $clinic = $auth->clinic();
        $role = $db->value(
            'SELECT r.name_ar FROM user_roles ur JOIN roles r ON r.clinic_id = ur.clinic_id AND r.id = ur.role_id WHERE ur.clinic_id = ? AND ur.user_id = ? ORDER BY r.id LIMIT 1',
            [(int)($u['clinic_id'] ?? 0), (int)($u['id'] ?? 0)]
        );
        return [
            'clinicName' => $clinic['name'] ?? 'العيادة',
            'clinicTz' => $clinic['timezone'] ?? 'Africa/Cairo',
            'userName' => $u['display_name'] ?? '',
            'roleLabel' => $role ?? '',
            'notice' => Context::$session?->pullFlash('notice'),
        ];
    }
}
