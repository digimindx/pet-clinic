<?php
declare(strict_types=1);

use Clinic\Core\Router;

test('router: matches method and path, params, 404, 405 with Allow, HEAD', function () {
    $r = new Router();
    $r->get('/p/{id:int}', ['X', 'show'])->public();
    $r->post('/p/{id:int}', ['X', 'save'])->public();
    $r->get('/', ['X', 'home'])->public();
    eq($r->match('GET', '/p/12')['route']->params['id'], '12', 'int param');
    eq($r->match('GET', '/p/ab')['route'], null, 'non-int rejected');
    $m = $r->match('PUT', '/p/12');
    eq($m['route'], null);
    ok(in_array('GET', $m['allowed'], true) && in_array('POST', $m['allowed'], true), '405 lists methods');
    eq($r->match('GET', '/nope'), ['route' => null, 'allowed' => []], '404 has empty allowed');
    ok($r->match('HEAD', '/')['route'] !== null, 'HEAD uses GET route');
});

test('http: 404 and 405 pages, Allow header, security headers on them', function () {
    $c = new TestClient();
    $r = $c->get('/does-not-exist');
    eq($r->status, 404);
    has($r->body, 'الصفحة غير موجودة');
    has($r->headers['Content-Security-Policy'] ?? '', "frame-ancestors 'none'");
    $r = $c->request('PUT', '/login');
    eq($r->status, 405);
    has($r->headers['Allow'] ?? '', 'GET');
    eq($c->cookies, [], 'a 404/405 without cookie creates no session');
});

test('http: works in a subdirectory (base path)', function () {
    $c = new TestClient(null, '/clinic/public');
    $r = $c->get('/');
    eq($r->status, 303);
    eq($r->headers['Location'], '/clinic/public/login');
    $r = $c->get('/login');
    eq($r->status, 200);
    has($r->body, 'action="/clinic/public/login"');
    has($r->body, 'href="/clinic/public/assets/app.css"');
    $c->login('admin1', 'Admin-pass-12345');
    $r = $c->get('/');
    eq($r->status, 200, 'dashboard in subdirectory');
});

test('request: trailing slash, double slash, bad UTF-8 path', function () {
    $c = new TestClient();
    eq($c->get('/login/')->status, 200);
    eq($c->get('//login')->status, 200);
    eq($c->get('/%ff%fe')->status, 400);
});
