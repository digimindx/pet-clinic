<?php
declare(strict_types=1);

namespace Clinic\Http\Middleware;

use Clinic\Core\Context;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Validator;
use Clinic\Http\Middleware;

/**
 * Step 7. Runs the route's validation rules. The handler only ever sees $req->attrs['input']: declared fields only,
 * trimmed, type-checked. If a field fails, the user goes back to the form with the messages and what they typed
 * (never passwords). Routes without rules get an empty input array.
 */
final class ValidateInput implements Middleware
{
    private const NEVER_FLASH = '/pass/i';

    public function handle(Request $req, callable $next): Response
    {
        $route = $req->attrs['route'] ?? null;
        $req->attrs['input'] = [];
        if ($route !== null) {
            if ($route->rules !== []) {
                $source = $req->method === 'GET' || $req->method === 'HEAD' ? $req->query : $req->post;
                $v = new Validator($source, $route->rules);
                if ($v->fails()) {
                    $old = [];
                    foreach ($source as $k => $val) {
                        if (is_string($k) && is_string($val) && $k !== '_csrf' && !preg_match(self::NEVER_FLASH, $k) && isset($route->rules[$k])) {
                            $old[$k] = str_cut($val, 200);
                        }
                    }
                    Context::$session?->flash('errors', $v->errors());
                    Context::$session?->flash('old', $old);
                    $to = $route->invalidRedirect ?? $req->path;
                    if ($route->invalidRedirect !== null) {
                        // /clients/{id}/edit -> /clients/12/edit, so an edit form gets its own errors back.
                        // Only route params are substituted, and an {id:int} param can only be digits.
                        $to = (string)preg_replace_callback(
                            '/\{([a-z_]+)\}/',
                            static fn(array $m): string => (string)($route->params[$m[1]] ?? ''),
                            $route->invalidRedirect
                        );
                    }
                    return Response::redirect($req->url($to));
                }
                $req->attrs['input'] = $v->clean();
            }
            $req->attrs['validated'] = true;
        }
        return $next($req);
    }
}
