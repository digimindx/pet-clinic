<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\ErrorHandler;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Http\Middleware;
use Throwable;

/**
 * Step 1b. Sits just inside SecurityHeaders: any exception from a later step (403, 404, 429, a crashed handler)
 * becomes a friendly error page HERE, so the security headers still get added to it.
 */
final class ErrorBoundary implements Middleware
{
    public function __construct(private ErrorHandler $errors)
    {
    }

    public function handle(Request $req, callable $next): Response
    {
        try {
            return $next($req);
        } catch (Throwable $e) {
            return $this->errors->handle($e, $req);
        }
    }
}
