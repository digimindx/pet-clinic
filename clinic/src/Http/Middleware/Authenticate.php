<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Gate;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Session;
use Clinic\Http\Middleware;

/**
 * Step 4. For every non-public route: there must be a valid logged-in user, otherwise redirect to /login.
 * A user flagged must_change_password can only reach /password/change and /logout.
 */
final class Authenticate implements Middleware
{
    private const ALLOWED_WHEN_MUST_CHANGE = ['/password/change', '/logout'];

    public function __construct(private Auth $auth, private Session $session, private Db $db)
    {
    }

    public function handle(Request $req, callable $next): Response
    {
        $route = $req->attrs['route'] ?? null;
        if ($route === null || $route->access === 'public') {
            // Public pages still know who is logged in (header shows the name), but never require it.
            if ($route !== null && $this->session->started()) {
                $this->attach($req);
            }
            return $next($req);
        }
        if (!$this->session->started() || !$this->attach($req)) {
            if ($this->session->started() && $this->session->get('uid') !== null) {
                $this->session->destroy(); // stale: timed out, disabled, or password changed elsewhere
            }
            return Response::redirect($req->url('/login'));
        }
        $u = Context::$user;
        if ((int)$u['must_change_password'] === 1 && !in_array($req->path, self::ALLOWED_WHEN_MUST_CHANGE, true)) {
            return Response::redirect($req->url('/password/change'));
        }
        return $next($req);
    }

    private function attach(Request $req): bool
    {
        $u = $this->auth->user();
        if ($u === null) {
            return false;
        }
        $req->attrs['user'] = $u;
        Context::$user = $u;
        Context::$gate = new Gate($this->db, (int)$u['clinic_id'], (int)$u['id']);
        return true;
    }
}
