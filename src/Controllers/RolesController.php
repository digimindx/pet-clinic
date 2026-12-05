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
 * الأدوار والصلاحيات: one role at a time, its permission checkboxes, one save.
 *
 * The permission check stays in one place (Core\Gate, user_roles -> role_permissions -> permissions); this screen
 * only writes role_permissions. A guard refuses any save that would leave the clinic without an active user who
 * can still open this screen.
 */
final class RolesController
{
    /** permission prefix => area shown on the screen, in this order */
    private const AREAS = [
        'owner' => 'العملاء والحيوانات',
        'patient' => 'العملاء والحيوانات',
        'visit' => 'الفحوصات والتطعيمات',
        'vaccination' => 'الفحوصات والتطعيمات',
        'appointment' => 'المواعيد',
        'invoice' => 'الفواتير والمدفوعات',
        'payment' => 'الفواتير والمدفوعات',
        'stock' => 'المخزون',
        'lookup' => 'القوائم المرجعية',
        'report' => 'التقارير',
        'user' => 'الإدارة والأمان',
        'settings' => 'الإدارة والأمان',
        'audit' => 'الإدارة والأمان',
    ];

    /** the order the areas appear in, so the screen does not jump around between roles */
    private const AREA_ORDER = [
        'العملاء والحيوانات',
        'الفحوصات والتطعيمات',
        'المواعيد',
        'الفواتير والمدفوعات',
        'المخزون',
        'القوائم المرجعية',
        'التقارير',
        'الإدارة والأمان',
        'أخرى',
    ];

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
        $roles = $this->users->roles($cid);
        if ($roles === []) {
            throw new HttpException(404);
        }
        $wanted = (int)($req->attrs['input']['role'] ?? 0);
        $current = $roles[0];
        foreach ($roles as $r) {
            if ((int)$r['id'] === $wanted) {
                $current = $r;
            }
        }
        $granted = $this->users->rolePermissions($cid, (int)$current['id']);
        $manageId = (int)($this->users->permissionId(Users::MANAGE_PERMISSION) ?? 0);
        $isOwnerRole = (string)$current['code'] === Users::OWNER_ROLE;

        return Response::html($this->view->render('settings/roles', $this->vars() + [
            'title' => 'الأدوار والصلاحيات',
            'roles' => $roles,
            'current' => $current,
            'counts' => $this->users->userCounts($cid),
            'groups' => $this->groups($granted, $manageId, $isOwnerRole),
            'isOwnerRole' => $isOwnerRole,
        ]));
    }

    public function save(Request $req): Response
    {
        $cid = $this->cid();
        $in = $req->attrs['input'];
        $roleId = (int)$in['role_id'];
        $role = $this->users->role($cid, $roleId);
        if ($role === null) {
            throw new HttpException(404);
        }

        $known = [];
        foreach ($this->users->permissions() as $p) {
            $known[(int)$p['id']] = true;
        }
        $raw = $req->post['permissions'] ?? [];
        $ids = [];
        if (is_array($raw)) {
            foreach ($raw as $v) {
                if (!is_string($v) && !is_int($v)) {
                    continue;
                }
                $n = (int)$v;
                if (isset($known[$n])) {
                    $ids[$n] = $n;
                }
            }
        }
        $ids = array_values($ids);
        sort($ids);

        $manageId = (int)($this->users->permissionId(Users::MANAGE_PERMISSION) ?? 0);
        if ($manageId > 0 && !in_array($manageId, $ids, true)) {
            if ((string)$role['code'] === Users::OWNER_ROLE) {
                return $this->back($roleId, 'دور مالك العيادة لازم يفضل معاه صلاحية إدارة المستخدمين.');
            }
            if ($this->users->otherUsersWithManage($cid, $roleId) === 0) {
                return $this->back($roleId, 'لو شلت صلاحية إدارة المستخدمين من الدور ده، مفيش مستخدم نشط هيفضل يقدر يدخل شاشة المستخدمين.');
            }
        }

        $this->users->saveRolePermissions($cid, $roleId, $ids);
        $this->audit->log($cid, $this->uid(), 'role.permissions_updated', 'role', $roleId, ['role' => (string)$role['code'], 'count' => count($ids)], $req->ip());
        Context::$session?->flash('notice', 'تم حفظ صلاحيات الدور.');
        return Response::redirect($req->url('/settings/roles?role=' . $roleId));
    }

    /**
     * @param list<int> $granted
     * @return list<array{label:string,items:list<array{id:int,code:string,label:string,on:bool,locked:bool}>}>
     */
    private function groups(array $granted, int $manageId, bool $isOwnerRole): array
    {
        $buckets = [];
        foreach ($this->users->permissions() as $p) {
            $area = self::AREAS[explode('.', (string)$p['code'])[0]] ?? 'أخرى';
            $buckets[$area][] = [
                'id' => (int)$p['id'],
                'code' => (string)$p['code'],
                'label' => (string)$p['description_ar'],
                'on' => in_array((int)$p['id'], $granted, true),
                'locked' => $isOwnerRole && (int)$p['id'] === $manageId,
            ];
        }
        $groups = [];
        foreach (self::AREA_ORDER as $area) {
            if (isset($buckets[$area])) {
                $groups[] = ['label' => $area, 'items' => $buckets[$area]];
            }
        }
        return $groups;
    }

    private function back(int $roleId, string $error): Response
    {
        Context::$session?->flash('error', $error);
        return Response::redirect(url('/settings/roles?role=' . $roleId));
    }

    /** @return array<string,mixed> */
    private function vars(): array
    {
        return Layout::vars($this->db, $this->auth) + [
            'active' => 'roles',
            'error' => Context::$session?->pullFlash('error'),
        ];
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
