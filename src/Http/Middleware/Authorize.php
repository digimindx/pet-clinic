<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Context;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Http\Middleware;

/**
 * Step 6. Default deny. Public routes pass. A route with no access declaration is refused (403) even for admins.
 * A route with permissions needs the user to hold at least one of them. Marks the request "authorized" for the kernel guard.
 */
final class Authorize implements Middleware
{
    public function handle(Request $req, callable $next): Response
    {
        $route = $req->attrs['route'] ?? null;
        if ($route !== null) {
            if ($route->access === 'public') {
                $req->attrs['authorized'] = true;
            } elseif ($route->access === 'auth' && Context::$user !== null && ($route->perms === [] || (Context::$gate?->can(...$route->perms) ?? false))) {
                $req->attrs['authorized'] = true;
            } else {
                throw new HttpException(403);
            }
        }
        return $next($req);
    }
}
