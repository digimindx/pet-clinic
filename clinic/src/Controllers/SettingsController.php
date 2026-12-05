<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Settings;
use Clinic\Core\View;

/**
 * الإعدادات: the clinic's own numbers. Right now one: how many days ahead متابعة التطعيمات looks.
 * Guarded by settings.manage, which the clinic owner holds and the manager role does not.
 */
final class SettingsController
{
    private const MIN_DAYS = 1;
    private const MAX_DAYS = 90;

    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private Settings $settings,
    ) {
    }

    public function show(Request $req): Response
    {
        return Response::html($this->view->render('settings/clinic', Layout::vars($this->db, $this->auth) + [
            'title' => 'الإعدادات',
            'active' => 'settings',
            'dueDays' => $this->dueDays(),
            'accent' => (string)$this->settings->get($this->cid(), 'accent', 'teal'),
            'palettes' => AppearanceController::PALETTES,
            'logoFile' => (string)$this->settings->get($this->cid(), 'logo_file', ''),
            'minDays' => self::MIN_DAYS,
            'maxDays' => self::MAX_DAYS,
        ]));
    }

    public function save(Request $req): Response
    {
        $cid = $this->cid();
        $days = (int)$req->attrs['input']['vaccination_due_days'];
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            Context::$session?->flash('notice', 'نافذة المتابعة من ' . self::MIN_DAYS . ' إلى ' . self::MAX_DAYS . ' يوم.');
            return Response::redirect($req->url('/settings'));
        }
        $this->settings->set($cid, 'vaccination_due_days', (string)$days, $this->uid());
        $this->audit->log($cid, $this->uid(), 'settings.updated', 'settings', 0, [
            'keys' => ['vaccination_due_days'],
            'vaccination_due_days' => $days,
        ], $req->ip());
        Context::$session?->flash('notice', 'اتحفظ: متابعة التطعيمات بقت على ' . $days . ' يوم.');
        return Response::redirect($req->url('/settings'));
    }

    private function dueDays(): int
    {
        $v = (int)$this->settings->get($this->cid(), 'vaccination_due_days', '7');
        return ($v >= self::MIN_DAYS && $v <= self::MAX_DAYS) ? $v : 7;
    }

    private function cid(): int
    {
        return (int)(Context::$user['clinic_id'] ?? 0);
    }

    private function uid(): int
    {
        return (int)(Context::$user['id'] ?? 0);
    }
}
