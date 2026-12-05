<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Repositories\Notifications;

/**
 * تعليم التنبيهات كمقروءة.
 *
 * المفاتيح بتتحسب هنا من نفس الكود اللي بيرسم الجرس — مفيش مفتاح جاي من الفورم، فمحدش يقدر يعلّم
 * تنبيهات مش بتاعته أو يزوّر عدّاد.
 */
final class NotificationsController
{
    public function __construct(private Db $db, private Auth $auth, private Notifications $notifications)
    {
    }

    public function read(Request $req): Response
    {
        $cid = (int)Context::$user['clinic_id'];
        $uid = (int)Context::$user['id'];
        $tz = (string)(Layout::vars($this->db, $this->auth)['clinicTz'] ?? 'Africa/Cairo');
        $items = $this->notifications->items($cid, $tz, can('patient.read', 'vaccination.write'), can('appointment.read'), can('user.manage'));
        $this->notifications->markRead($cid, $uid, array_map(static fn (array $i): string => $i['key'], $items));
        $in = $req->attrs['input'] ?? [];
        if ($in === []) { $in = $req->post; }
        $back = (string)($in['back'] ?? '/');
        if (str_starts_with($back, '//') || preg_match('~^/[A-Za-z0-9\-_/?=&%.]*$~', $back) !== 1) {
            $back = '/';
        }
        return Response::redirect($req->url($back));
    }
}
