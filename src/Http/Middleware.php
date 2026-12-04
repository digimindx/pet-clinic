<?php
declare(strict_types=1);

namespace Clinic\Http;

use Clinic\Core\Request;
use Clinic\Core\Response;

/** One step of the pipeline. Call $next($req) to continue, or return a Response to stop here. */
interface Middleware
{
    public function handle(Request $req, callable $next): Response;
}
