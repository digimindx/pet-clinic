<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Auth;
use Clinic\Core\Clock;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use DateTimeZone;

/** The home screen. For now an empty shell: the cards and tables fill in as the modules are built. */
final class DashboardController
{
    public function __construct(private View $view, private Db $db, private ?Auth $auth = null)
    {
    }

    public function index(Request $req): Response
    {
        $v = Layout::vars($this->db, $this->auth ?? throw new \LogicException('no auth'));
        $today = Clock::now()->setTimezone(new DateTimeZone((string)$v['clinicTz']));
        return Response::html($this->view->render('dashboard', $v + [
            'title' => 'الرئيسية',
            'today' => ar_date($today),
            'active' => 'dashboard',
        ]));
    }
}
