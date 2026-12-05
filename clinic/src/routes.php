<?php
declare(strict_types=1);

use Clinic\Controllers\AuthController;
use Clinic\Controllers\DashboardController;
use Clinic\Core\Router;

/**
 * THE ROUTE TABLE. One line per page: method, path, [Controller, action], then who may call it.
 * A route with no ->public() / ->authenticated() / ->perm() is denied (default deny).
 *
 *   ->public()                 anyone, no login
 *   ->authenticated()          any logged-in user
 *   ->perm('a.b', 'c.d')       logged in AND holds at least one of these permissions
 *   ->validate([...], '/x')    input rules; on failure redirect to '/x' (default: same path) with messages
 *   ->rate('login', 20, 300)   extra per-IP limit for POSTs on this route: bucket, max, seconds
 */
return static function (Router $r): void {
    $r->get('/login', [AuthController::class, 'showLogin'])->public()->name('login');
    $r->post('/login', [AuthController::class, 'login'])->public()
        ->validate(['username' => ['required', 'string', 'max:64'], 'password' => ['required', 'raw', 'max:1024']], '/login')
        ->rate('login', 20, 300);
    $r->post('/logout', [AuthController::class, 'logout'])->authenticated();
    $r->get('/password/change', [AuthController::class, 'showChangePassword'])->authenticated();
    $r->post('/password/change', [AuthController::class, 'changePassword'])->authenticated()
        ->validate([
            'current_password' => ['required', 'raw', 'max:1024'],
            'new_password' => ['required', 'raw', 'min:12', 'max:1024'],
            'new_password_confirm' => ['required', 'raw', 'same:new_password'],
        ], '/password/change');
    $r->get('/', [DashboardController::class, 'index'])->authenticated()->name('dashboard');
};
