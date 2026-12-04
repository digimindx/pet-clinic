<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Context;
use Clinic\Core\Csrf;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Session;
use Clinic\Http\Middleware;

/** Step 2. Opens the session (cookie in, cookie out) around the rest of the pipeline. */
final class StartSession implements Middleware
{
    public function __construct(private Session $session)
    {
    }

    public function handle(Request $req, callable $next): Response
    {
        $hasCookie = isset($req->cookies[$this->session->cookieName()]) || isset($req->cookies['__Host-clinic_sid']) || isset($req->cookies['clinic_sid']);
        // Unknown URLs without a cookie (scanners, 404s) do not create a session file.
        if (!isset($req->attrs['route']) && !$hasCookie) {
            return $next($req);
        }
        $fresh = $this->session->start($req);
        Context::$session = $this->session;
        Context::$csrf = new Csrf($this->session);
        if (!$fresh) {
            $this->session->flash('notice', 'انتهت الجلسة، سجّل الدخول مرة أخرى.');
        }
        try {
            $res = $next($req);
        } catch (\Throwable $e) {
            $this->session->abort();
            throw $e;
        }
        $this->session->commit($res);
        return $res;
    }
}
