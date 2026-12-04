<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Config;
use Clinic\Core\HttpException;
use Clinic\Core\RateLimiter;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Http\Middleware;

/** Step 3. Per-IP counters: one global bucket for every request, plus the route's own bucket (login). */
final class RateLimit implements Middleware
{
    public function __construct(private RateLimiter $limiter, private Config $config)
    {
    }

    public function handle(Request $req, callable $next): Response
    {
        $ip = $req->ip();
        [$ok, $retry] = $this->limiter->hit('global|' . $ip, (int)$this->config->get('rate_limit.limit', 600), (int)$this->config->get('rate_limit.window_seconds', 60));
        if (!$ok) {
            throw new HttpException(429, '', ['Retry-After' => (string)$retry]);
        }
        $route = $req->attrs['route'] ?? null;
        if ($route !== null && $route->rate !== null && $req->method === 'POST') {
            [$bucket, $limit, $window] = $route->rate;
            [$ok, $retry] = $this->limiter->hit($bucket . '|' . $ip, $limit, $window);
            if (!$ok) {
                throw new HttpException(429, '', ['Retry-After' => (string)$retry]);
            }
        }
        return $next($req);
    }
}
