<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Auth;
use Clinic\Core\Config;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;

/** Login, logout, forced/voluntary password change. Input arrives already validated in $req->attrs['input']. */
final class AuthController
{
    public function __construct(private Auth $auth, private View $view, private Config $config, private Db $db)
    {
    }

    public function showLogin(Request $req): Response
    {
        if (Context::$user !== null) {
            return Response::redirect($req->url('/'));
        }
        $s = Context::$session;
        $clinic = $this->auth->clinic();
        return Response::html($this->view->render('login', [
            'title' => 'تسجيل الدخول',
            'clinicName' => $clinic['name'] ?? 'العيادة',
            'errors' => $s?->pullFlash('errors', []) ?? [],
            'old' => $s?->pullFlash('old', []) ?? [],
            'error' => $s?->pullFlash('error'),
            'notice' => $s?->pullFlash('notice'),
        ], 'plain'));
    }

    public function login(Request $req): Response
    {
        $in = $req->attrs['input'];
        [$result, $user] = $this->auth->attempt((string)$in['username'], (string)$in['password'], $req->ip());
        if ($result !== Auth::OK || $user === null) {
            // One message for every failure: wrong user, wrong password, locked, disabled.
            Context::$session?->flash('error', 'اسم المستخدم أو كلمة المرور غير صحيحة، أو الحساب مقفول مؤقتًا. حاول بعد قليل.');
            Context::$session?->flash('old', ['username' => str_cut((string)$in['username'], 64)]);
            return Response::redirect($req->url('/login'));
        }
        $this->auth->login($user, $req->ip());
        return Response::redirect($req->url('/'));
    }

    public function logout(Request $req): Response
    {
        $this->auth->logout($req->ip());
        return Response::redirect($req->url('/login'));
    }

    public function showChangePassword(Request $req): Response
    {
        $s = Context::$session;
        return Response::html($this->view->render('password_change', [
            'title' => 'تغيير كلمة المرور',
            'forced' => (int)Context::$user['must_change_password'] === 1,
            'errors' => $s?->pullFlash('errors', []) ?? [],
            'error' => $s?->pullFlash('error'),
            'minLength' => (int)$this->config->get('password_min_length', 12),
        ] + Layout::vars($this->db, $this->auth)));
    }

    public function changePassword(Request $req): Response
    {
        $in = $req->attrs['input'];
        $err = $this->auth->changePassword(Context::$user, (string)$in['current_password'], (string)$in['new_password'], $req->ip());
        if ($err !== null) {
            Context::$session?->flash('error', $err);
            return Response::redirect($req->url('/password/change'));
        }
        Context::$session?->flash('notice', 'تم تغيير كلمة المرور.');
        return Response::redirect($req->url('/'));
    }
}
