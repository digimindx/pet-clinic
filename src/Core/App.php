<?php
declare(strict_types=1);

namespace Clinic\Core;

use Clinic\Controllers\AppearanceController;
use Clinic\Controllers\AppointmentsController;
use Clinic\Controllers\AuthController;
use Clinic\Controllers\ClientsController;
use Clinic\Controllers\DashboardController;
use Clinic\Controllers\FollowUpsController;
use Clinic\Controllers\NotificationsController;
use Clinic\Controllers\RolesController;
use Clinic\Controllers\SettingsController;
use Clinic\Controllers\UsersController;
use Clinic\Controllers\VisitFilesController;
use Clinic\Controllers\VisitsController;
use Clinic\Http\Middleware\Authenticate;
use Clinic\Http\Middleware\Authorize;
use Clinic\Http\Middleware\ErrorBoundary;
use Clinic\Http\Middleware\RateLimit;
use Clinic\Http\Middleware\SecurityHeaders;
use Clinic\Http\Middleware\StartSession;
use Clinic\Http\Middleware\ValidateInput;
use Clinic\Http\Middleware\VerifyCsrf;
use Clinic\Repositories\Appointments;
use Clinic\Repositories\FollowUps;
use Clinic\Repositories\Lookups;
use Clinic\Repositories\Notifications;
use Clinic\Repositories\Owners;
use Clinic\Repositories\Patients;
use Clinic\Repositories\Users;
use Clinic\Repositories\Visits;
use Throwable;

/** Wires the pieces together. Everything is built here, once per request, from config. */
final class App
{
    public static function run(string $root): void
    {
        $config = Config::load($root);
        $logger = new Logger($config->path('storage/logs'));
        ErrorHandler::register($logger);
        $kernel = self::kernel($config, $logger);
        try {
            $req = Request::fromGlobals((array)$config->get('trusted_proxies', []));
            $res = $kernel->handle($req);
        } catch (Throwable $e) {
            $res = (new ErrorHandler(new View($config->path('templates')), $logger, $config))->handle($e);
        }
        $res->send(($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD');
    }

    /** Builds the kernel. Tests call this too, with their own Config and Db. */
    public static function kernel(Config $config, Logger $logger, ?Db $db = null): Kernel
    {
        $view = new View($config->path('templates'));
        $errors = new ErrorHandler($view, $logger, $config);
        $router = new Router();
        (require $config->path('src/routes.php'))($router);
        $session = new Session($config);

        if ($db === null && $config->get('database') === null) {
            // Not installed yet: every request gets a 503 page, nothing else runs.
            return new Kernel($router, [new SecurityHeaders($config), new ErrorBoundary($errors), new class implements \Clinic\Http\Middleware {
                public function handle(Request $r, callable $n): Response
                {
                    throw new HttpException(503);
                }
            }], $errors, static fn(string $c) => new $c());
        }
        $db ??= Db::connect((array)$config->get('database'));
        $csrfHolder = new Csrf($session);
        $audit = new Audit($db, $logger);
        $auth = new Auth($db, $session, $csrfHolder, $audit, $config, new Settings($db));
        $limiter = new RateLimiter($config->path('storage/ratelimit'));

        $pipeline = [
            new SecurityHeaders($config),
            new ErrorBoundary($errors),
            new StartSession($session),
            new RateLimit($limiter, $config),
            new Authenticate($auth, $session, $db),
            new VerifyCsrf(),
            new Authorize(),
            new ValidateInput(),
        ];
        // One repository per table group, built once per request and handed to the controller that needs it.
        $owners = new Owners($db);
        $patients = new Patients($db);
        $lookups = new Lookups($db);
        $visits = new Visits($db);
        $users = new Users($db);
        $followUps = new FollowUps($db);
        $appointments = new Appointments($db);
        $crypto = Crypto::fromStorage($config->path('storage'));
        $factory = static function (string $class) use ($auth, $view, $db, $audit, $config, $owners, $patients, $lookups, $visits, $users, $followUps, $appointments, $crypto) {
            return match ($class) {
                AuthController::class => new AuthController($auth, $view, $config, $db),
                DashboardController::class => new DashboardController($view, $db, $auth),
                ClientsController::class => new ClientsController($view, $db, $auth, $audit, $owners, $patients, $lookups, $visits),
                UsersController::class => new UsersController($view, $db, $auth, $audit, $users),
                RolesController::class => new RolesController($view, $db, $auth, $audit, $users),
                AppointmentsController::class => new AppointmentsController($view, $db, $auth, $audit, $appointments, $owners, $patients),
                FollowUpsController::class => new FollowUpsController($view, $db, $auth, $audit, $followUps, new Settings($db)),
                SettingsController::class => new SettingsController($view, $db, $auth, $audit, new Settings($db)),
                AppearanceController::class => new AppearanceController($db, $audit, new Settings($db)),
                NotificationsController::class => new NotificationsController($db, $auth, new Notifications($db)),
                VisitsController::class => new VisitsController($view, $db, $auth, $audit, $crypto),
                VisitFilesController::class => new VisitFilesController($db, $audit, $crypto, $config),
                default => throw new \LogicException('Unknown controller ' . $class),
            };
        };
        return new Kernel($router, $pipeline, $errors, $factory);
    }
}
