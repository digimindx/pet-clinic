<?php
declare(strict_types=1);

namespace Clinic\Controllers;

use Clinic\Core\Audit;
use Clinic\Core\Auth;
use Clinic\Core\Context;
use Clinic\Core\Db;
use Clinic\Core\HttpException;
use Clinic\Core\Request;
use Clinic\Core\Response;
use Clinic\Core\View;
use Clinic\Repositories\Users;

/**
 * المستخدمون: create a user, edit one, deactivate/reactivate, assign a role, reset a password.
 *
 * Rules this controller keeps:
 *  - the route carries the permission (user.manage); the page only hides links;
 *  - every id from the URL is looked up inside the logged-in user's clinic, otherwise 404;
 *  - the clinic owner's account (role "admin") can never be deactivated or demoted while it is the last one;
 *  - nobody changes their own role or deactivates themselves;
 *  - a new or reset password is always flagged must_change_password, so it is changed at first login;
 *  - audit rows carry the field names only, never values, and never a password.
 */
final class UsersController
{
    public function __construct(
        private View $view,
        private Db $db,
        private Auth $auth,
        private Audit $audit,
        private Users $users,
    ) {
    }

    public function index(Request $req): Response
    {
        $cid = $this->cid();
        return Response::html($this->view->render('settings/users', $this->vars('users') + [
            'title' => 'المستخدمون',
            'rows' => $this->users->all($cid),
            'me' => $this->uid(),
            'owners' => $this->users->activeOwners($cid),
            'ownerRoleId' => $this->ownerRoleId(),
        ]));
    }

    public function create(Request $req): Response
    {
        return Response::html($this->view->render('settings/user_form', $this->vars('users') + $this->formState() + [
            'title' => 'مستخدم جديد',
            'user' => null,
            'roles' => $this->users->roles($this->cid()),
            'action' => url('/settings/users'),
            'isOwnerRole' => (string)$this->ownerRoleId(),
        ]));
    }

    public function store(Request $req): Response
    {
        $cid = $this->cid();
        $in = $req->attrs['input'];
        $username = strtolower((string)$in['username']);
        $email = $in['email'] !== null ? strtolower((string)$in['email']) : null;
        $roleId = (int)$in['role_id'];

        $errors = [];
        if ($this->users->usernameTaken($cid, $username)) {
            $errors['username'] = 'اسم المستخدم محجوز في العيادة دي.';
        }
        if ($email !== null && $this->users->emailTaken($cid, $email)) {
            $errors['email'] = 'البريد ده مسجّل لمستخدم آخر.';
        }
        if ($this->users->role($cid, $roleId) === null) {
            $errors['role_id'] = 'اختر الدور من القائمة.';
        }
        if ($errors !== []) {
            return $this->back('/settings/users/new', $errors, $in);
        }

        $id = $this->users->create($cid, [
            'username' => $username,
            'display_name' => (string)$in['display_name'],
            'email' => $email,
            'password_hash' => Auth::hash((string)$in['password']),
            'must_change_password' => 1,
        ], [$roleId], $this->uid());
        $this->audit->log($cid, $this->uid(), 'user.created', 'user', $id, ['fields' => ['username', 'display_name', 'email', 'role_id']], $req->ip());
        Context::$session?->flash('notice', 'تم إضافة المستخدم. لازم يغيّر كلمة المرور عند أول دخول.');
        return Response::redirect($req->url('/settings/users'));
    }

    public function edit(Request $req): Response
    {
        $user = $this->find($req);
        return Response::html($this->view->render('settings/user_form', $this->vars('users') + $this->formState() + [
            'title' => 'تعديل المستخدم',
            'user' => $user,
            'roles' => $this->users->roles($this->cid()),
            'action' => url('/settings/users/' . (int)$user['id']),
            'isOwnerRole' => (string)$this->ownerRoleId(),
            'isMe' => (int)$user['id'] === $this->uid(),
            'isOwner' => $this->users->isOwner($this->cid(), (int)$user['id']),
        ]));
    }

    public function update(Request $req): Response
    {
        $cid = $this->cid();
        $user = $this->find($req);
        $id = (int)$user['id'];
        $in = $req->attrs['input'];
        $back = '/settings/users/' . $id;

        $roleId = (int)$in['role_id'];
        $active = isset($in['active']) && (string)$in['active'] === '1';
        $oldRoleId = (int)($user['role_id'] ?? 0);
        $oldActive = (int)$user['active'] === 1;
        $email = $in['email'] !== null ? strtolower((string)$in['email']) : null;

        $errors = [];
        if ($this->users->role($cid, $roleId) === null) {
            $errors['role_id'] = 'اختر الدور من القائمة.';
        }
        if ($email !== null && $this->users->emailTaken($cid, $email, $id)) {
            $errors['email'] = 'البريد ده مسجّل لمستخدم آخر.';
        }
        if ($id === $this->uid() && ($roleId !== $oldRoleId || $active !== $oldActive)) {
            // nobody edits their own role or state: that is how a clinic locks itself out
            return $this->back($back, ['role_id' => 'مش مسموح تغيّر دورك أو توقف حسابك بنفسك. اطلب من مدير نظام تاني.'], $in);
        }
        $losesOwner = $this->users->isOwner($cid, $id) && (!$active || $roleId !== $oldRoleId);
        if ($losesOwner && $this->users->activeOwners($cid) <= 1) {
            $errors['role_id'] = 'ده حساب مالك العيادة الوحيد. مش مسموح يتوقف أو يتغيّر دوره.';
        }
        if ($errors !== []) {
            return $this->back($back, $errors, $in);
        }

        $data = ['display_name' => (string)$in['display_name'], 'email' => $email, 'active' => $active ? 1 : 0];
        $changed = [];
        foreach ($data as $k => $v) {
            if ((string)($user[$k] ?? '') !== (string)($v ?? '')) {
                $changed[] = $k;
            }
        }
        if ($roleId !== $oldRoleId) {
            $changed[] = 'role_id';
        }
        if ($changed === []) {
            Context::$session?->flash('notice', 'لا يوجد تغيير لحفظه.');
            return Response::redirect($req->url($back));
        }
        $this->users->update($cid, $id, $data);
        if ($roleId !== $oldRoleId) {
            $this->users->setRole($cid, $id, $roleId);
        }
        $this->audit->log($cid, $this->uid(), 'user.updated', 'user', $id, ['fields' => $changed], $req->ip());
        Context::$session?->flash('notice', 'تم حفظ التعديلات.');
        return Response::redirect($req->url($back));
    }

    /** Admin sets a new password; the user must change it at the next login and is logged out everywhere now. */
    public function resetPassword(Request $req): Response
    {
        $cid = $this->cid();
        $user = $this->find($req);
        $id = (int)$user['id'];
        if ($id === $this->uid()) {
            return $this->back('/settings/users/' . $id, ['password' => 'كلمة مرورك بتتغيّر من صفحة تغيير كلمة المرور.'], []);
        }
        $in = $req->attrs['input'];
        $this->users->setPassword($cid, $id, Auth::hash((string)$in['password']), true);
        $this->audit->log($cid, $this->uid(), 'user.password_reset', 'user', $id, [], $req->ip());
        Context::$session?->flash('notice', 'تم تغيير كلمة المرور. المستخدم لازم يغيّرها عند أول دخول، وأي جلسة مفتوحة له اتقفلت.');
        return Response::redirect($req->url('/settings/users/' . $id));
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string,mixed> */
    private function find(Request $req): array
    {
        $id = (int)($req->attrs['route']->params['id'] ?? 0);
        $user = $this->users->find($this->cid(), $id);
        if ($user === null) {
            throw new HttpException(404);
        }
        return $user;
    }

    private function ownerRoleId(): int
    {
        $id = $this->db->value('SELECT id FROM roles WHERE clinic_id = ? AND code = ?', [$this->cid(), Users::OWNER_ROLE]);
        return $id === null ? 0 : (int)$id;
    }

    /** @return array<string,mixed> */
    private function vars(string $active): array
    {
        return Layout::vars($this->db, $this->auth) + ['active' => $active];
    }

    /** @return array{errors:array<string,string>,old:array<string,mixed>} */
    private function formState(): array
    {
        $s = Context::$session;
        return ['errors' => $s?->pullFlash('errors', []) ?? [], 'old' => $s?->pullFlash('old', []) ?? []];
    }

    /**
     * @param array<string,string> $errors
     * @param array<string,mixed> $old
     */
    private function back(string $to, array $errors, array $old = []): Response
    {
        $s = Context::$session;
        $s?->flash('errors', $errors);
        $keep = [];
        foreach ($old as $k => $v) {
            if (is_string($k) && (is_string($v) || is_int($v))) {
                $keep[$k] = str_cut((string)$v, 200);
            }
        }
        if ($keep !== []) {
            $s?->flash('old', $keep);
        }
        return Response::redirect(url($to));
    }

    private function cid(): int
    {
        return (int)(Context::$user['clinic_id'] ?? 0);
    }

    private function uid(): int
    {
        return (int)(Context::$user['id'] ?? 0);
    }
}
