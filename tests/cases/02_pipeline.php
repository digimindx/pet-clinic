<?php
declare(strict_types=1);

use Clinic\Core\App;
use Clinic\Core\Kernel;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\Router;
use Clinic\Http\Middleware;
use Clinic\Http\Middleware\SecurityHeaders;

test('pipeline: steps run in the documented order', function () {
    $log = [];
    $mk = static fn(string $n) => new class ($n, $log) implements Middleware {
        public function __construct(private string $n, private array &$log)
        {
        }

        public function handle(Request $r, callable $next): Response
        {
            $this->log[] = $this->n;
            return $next($r);
        }
    };
    $order = ['SecurityHeaders', 'ErrorBoundary', 'StartSession', 'RateLimit', 'Authenticate', 'VerifyCsrf', 'Authorize', 'ValidateInput'];
    $real = (new ReflectionClass(Kernel::class))->getProperty('pipeline');
    $kernel = TestEnv::kernel();
    $names = array_map(static fn($m) => (new ReflectionClass($m))->getShortName(), $real->getValue($kernel));
    eq($names, $order, 'pipeline order');
});

test('pipeline: a handler cannot run without Authorize and ValidateInput', function () {
    $called = false;
    $router = new Router();
    $router->get('/x', ['Probe', 'run'])->public();
    $k = new Kernel($router, [new SecurityHeaders(TestEnv::$config)], $eh = new Clinic\Core\ErrorHandler(new Clinic\Core\View(TestEnv::$root . '/templates'), TestEnv::$logger, TestEnv::$config), function ($c) use (&$called) {
        return new class ($called) {
            public function __construct(private bool &$c)
            {
            }

            public function run(): Response
            {
                $this->c = true;
                return new Response(200, 'LEAK');
            }
        };
    });
    $res = $k->handle(Request::make('GET', '/x'));
    eq($res->status, 500, 'guard refuses');
    ok(!$called, 'handler was not called');
    lacks($res->body, 'LEAK');
});

test('auth gate: unauthenticated requests never reach a protected route', function () {
    $c = new TestClient();
    foreach (['/', '/password/change'] as $p) {
        $r = $c->get($p);
        eq($r->status, 303, $p);
        eq($r->headers['Location'], '/login', $p);
    }
    $r = $c->post('/logout', ['_csrf' => 'x']);
    eq($r->headers['Location'] ?? '', '/login', 'logout unauthenticated');
});

test('default deny: a route with no access declaration is refused, even for an admin', function () {
    $router = new Router();
    $router->get('/secret', ['Clinic\Controllers\DashboardController', 'index']); // forgot ->perm()
    $k = TestEnv::kernel();
    $prop = (new ReflectionClass($k))->getProperty('router');
    $prop->setValue($k, $router);
    $c = new TestClient($k);
    // session needs a login, but /login is not in this router: log in with the real kernel, reuse cookies
    $real = new TestClient();
    $real->login('admin1', 'Admin-pass-12345');
    $c->cookies = $real->cookies;
    eq($c->get('/secret')->status, 403);
});
