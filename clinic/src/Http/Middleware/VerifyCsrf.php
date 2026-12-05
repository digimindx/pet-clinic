<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Context;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Http\Middleware;

/** Step 5. Every POST (and any non-GET/HEAD/OPTIONS method) needs a valid token and a same-origin request. */
final class VerifyCsrf implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        if (isset($req->attrs['route']) && !$req->isSafeMethod()) {
            $csrf = Context::$csrf;
            if ($csrf === null || !$csrf->valid($req)) {
                throw new HttpException(403, 'csrf');
            }
        }
        return $next($req);
    }
}
