<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Settings;
use Clinic\Repositories\Notifications;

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
        $cid = (int)($u['clinic_id'] ?? 0);
        $uid = (int)($u['id'] ?? 0);
        $settings = new Settings($db);
        // المظهر: لكل مستخدم. اللون والشعار: للعيادة كلها، وبيتغيروا من إعدادات المالك بس.
        $theme = (string)$db->value('SELECT theme FROM users WHERE clinic_id = ? AND id = ?', [$cid, $uid]);
        if (!in_array($theme, ['light', 'dark', 'system'], true)) {
            $theme = 'light';
        }
        $accent = (string)$settings->get($cid, 'accent', 'teal');
        $logoFile = (string)$settings->get($cid, 'logo_file', '');
        $hasLogo = preg_match('/^logo-[a-f0-9]{16}\.(png|jpg|webp)$/', $logoFile) === 1;

        $items = [];
        $unread = 0;
        if ($cid > 0 && $uid > 0) {
            $repo = new Notifications($db);
            $items = $repo->items(
                $cid,
                (string)($clinic['timezone'] ?? 'Africa/Cairo'),
                can('patient.read', 'vaccination.write'),
                can('appointment.read'),
                can('user.manage'),
                appt_scope()
            );
            $read = $repo->readKeys($cid, $uid);
            foreach ($items as $item) {
                if (!in_array($item['key'], $read, true)) {
                    $unread++;
                }
            }
        }
        $back = (string)($_SERVER['REQUEST_URI'] ?? '/');
        if (preg_match('~^/[A-Za-z0-9\-_/?=&%.]*$~', $back) !== 1) {
            $back = '/';
        }

        return [
            'clinicName' => $clinic['name'] ?? 'العيادة',
            'theme' => $theme,
            'accent' => $accent,
            'hasLogo' => $hasLogo,
            'notifications' => $items,
            'notifUnread' => $unread,
            'backPath' => $back,
            'clinicTz' => $clinic['timezone'] ?? 'Africa/Cairo',
            'userName' => $u['display_name'] ?? '',
            'roleLabel' => $role ?? '',
            'notice' => Context::$session?->pullFlash('notice'),
        ];
    }
}
