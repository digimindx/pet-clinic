<?php
declare(strict_types=1);

namespace Clinic\Core;

use Clinic\Http\Middleware;
use LogicException;
use Throwable;

/**
 * The request pipeline. Order is fixed:
 *   SecurityHeaders > ErrorBoundary > StartSession > RateLimit > Authenticate > VerifyCsrf > Authorize > ValidateInput > handler
 * The route is matched first (so 404/405 are known) but the handler can only run at the end of the chain.
 * A guard refuses to call any handler that did not pass Authorize AND ValidateInput.
 */
final class Kernel
{
    /** @param list<Middleware> $pipeline */
    public function __construct(
        private Router $router,
        private array $pipeline,
        private ErrorHandler $errors,
        private \Closure $controllerFactory,
    ) {
    }

    public function handle(Request $req): Response
    {
        Context::$request = $req;
        try {
            $m = $this->router->match($req->method, $req->path);
            if ($m['route'] !== null) {
                $req->attrs['route'] = $m['route'];
            } else {
                $req->attrs['allowed'] = $m['allowed'];
            }
            $core = fn(Request $r): Response => $this->dispatch($r);
            $chain = array_reduce(
                array_reverse($this->pipeline),
                static fn(callable $next, Middleware $mw): callable => static fn(Request $r): Response => $mw->handle($r, $next),
                $core
            );
            return $chain($req);
        } catch (Throwable $e) {
            return $this->errors->handle($e, $req);
        } finally {
            Context::reset();
        }
    }

    private function dispatch(Request $req): Response
    {
        $route = $req->attrs['route'] ?? null;
        if ($route === null) {
            $allowed = $req->attrs['allowed'] ?? [];
            if ($allowed === []) {
                throw new HttpException(404);
            }
            throw new HttpException(405, '', ['Allow' => implode(', ', $allowed)]);
        }
        if (empty($req->attrs['authorized']) || empty($req->attrs['validated'])) {
            throw new LogicException('Handler reached without passing the full pipeline');
        }
        [$class, $method] = $route->handler;
        $controller = ($this->controllerFactory)($class);
        $res = $controller->$method($req);
        if (!$res instanceof Response) {
            throw new LogicException($class . '::' . $method . ' did not return a Response');
        }
        return $res;
    }
}
