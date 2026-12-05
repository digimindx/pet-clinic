<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Config;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Http\Middleware;

/** Step 1. Wraps everything, so errors, redirects and 404s carry the headers too. */
final class SecurityHeaders implements Middleware
{
    public function __construct(private Config $config)
    {
    }

    public function handle(Request $req, callable $next): Response
    {
        $res = $next($req);
        $res->headers += [
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
        if (!isset($res->headers['Cache-Control'])) {
            $res->headers['Cache-Control'] = 'no-store';
            $res->headers['Pragma'] = 'no-cache';
        }
        if ($req->isHttps() && $this->config->get('hsts', true)) {
            $res->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        return $res;
    }
}
