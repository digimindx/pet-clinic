<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Auth;
use Clinic\Core\Clock;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use Clinic\Repositories\Appointments;
use DateTimeZone;

/**
 * The home screen. The two cards whose data exists today (clients, animals) show real, clinic-scoped counts;
 * the rest stay as dashes until their modules are built.
 */
final class DashboardController
{
    public function __construct(private View $view, private Db $db, private ?Auth $auth = null)
    {
    }

    public function index(Request $req): Response
    {
        $v = Layout::vars($this->db, $this->auth ?? throw new \LogicException('no auth'));
        $tz = (string)$v['clinicTz'];
        $today = Clock::now()->setTimezone(new DateTimeZone($tz));
        $cid = (int)(Context::$user['clinic_id'] ?? 0);

        // Today's appointments: one range query for the card and the list under it.
        $appointments = new Appointments($this->db);
        [$from, $to] = $appointments->dayRange($today->format('Y-m-d'), $tz);
        $todayAppointments = [];
        foreach ($appointments->between($cid, $from, $to, appt_scope()) as $row) {
            $local = (new \DateTimeImmutable((string)$row['starts_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone($tz));
            // «9:30 ص»: the list says morning or evening instead of a bare 09:30.
            $row['time'] = ar_time_html($local);
            $todayAppointments[] = $row;
        }
        return Response::html($this->view->render('dashboard', $v + [
            'title' => 'الرئيسية',
            'today' => ar_date($today),
            'active' => 'dashboard',
            // one cheap query per card; soft-deleted rows and animals of deleted clients do not count
            'clientCount' => (int)$this->db->value('SELECT COUNT(*) FROM owners WHERE clinic_id = ? AND deleted_at IS NULL', [$cid]),
            'appointmentCount' => count($todayAppointments),
            'todayAppointments' => array_slice($todayAppointments, 0, 8),
            'statusLabels' => Appointments::LABELS,
            'animalCount' => (int)$this->db->value(
                'SELECT COUNT(*) FROM patients p JOIN owners o ON o.clinic_id = p.clinic_id AND o.id = p.owner_id'
                . ' WHERE p.clinic_id = ? AND p.deleted_at IS NULL AND o.deleted_at IS NULL',
                [$cid]
            ),
        ]));
    }
}
