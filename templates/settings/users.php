<?php
/**
 * المستخدمون: every account in the clinic, its role and state.
 * @var list<array<string,mixed>> $rows @var int $me @var int $owners @var int $ownerRoleId @var string $clinicTz
 */
?>
<div class="pagehead">
  <h2>المستخدمون</h2>
  <a class="btn" href="<?= e(url('/settings/users/new')) ?>">+ مستخدم جديد</a>
</div>

<p class="muted">
  كل مستخدم له دور واحد، والدور هو اللي بيحدد الصلاحيات.
  <a href="<?= e(url('/settings/roles')) ?>">تعديل صلاحيات الأدوار</a>.
</p>

<div class="card">
  <div class="cardhead">
    <b>حسابات العيادة</b>
    <span class="muted"><?= e(ar_count(count($rows), 'مستخدم واحد', 'مستخدمان', 'مستخدمين', 'مستخدم')) ?></span>
  </div>
  <div class="tablewrap"><table class="stack">
    <thead>
      <tr><th>الاسم</th><th>اسم المستخدم</th><th>الدور</th><th>آخر دخول</th><th>الحالة</th><th></th></tr>
    </thead>
    <tbody>
    <?php if ($rows === []): ?>
      <tr><td colspan="6" class="empty">لسه مفيش مستخدمين غيرك.</td></tr>
    <?php else: ?>
      <?php foreach ($rows as $u): ?>
        <?php $isMe = (int)$u['id'] === $me; $isOwner = (int)($u['role_id'] ?? 0) === $ownerRoleId; ?>
        <tr>
          <td data-label="الاسم">
            <?= e($u['display_name']) ?>
            <?php if ($isMe): ?><span class="tag">أنت</span><?php endif; ?>
            <?php if (!empty($u['email'])): ?><div class="muted l"><?= e($u['email']) ?></div><?php endif; ?>
          </td>
          <td class="l" data-label="اسم المستخدم"><?= e($u['username']) ?></td>
          <td data-label="الدور">
            <?= e($u['role_name'] ?? '—') ?>
            <?php if ($isOwner): ?><div class="muted">مالك العيادة</div><?php endif; ?>
          </td>
          <td data-label="آخر دخول"><?= e(dt_local($u['last_login_at'] !== null ? (string)$u['last_login_at'] : null, $clinicTz)) ?></td>
          <td data-label="الحالة">
            <?php if ((int)$u['active'] === 1): ?>
              <span class="tag">نشط</span>
            <?php else: ?>
              <span class="tag d">موقوف</span>
            <?php endif; ?>
            <?php if ((int)$u['must_change_password'] === 1): ?>
              <div class="muted">لازم يغيّر كلمة المرور</div>
            <?php endif; ?>
          </td>
          <td class="end"><a class="btn s sm" href="<?= e(url('/settings/users/' . (int)$u['id'])) ?>">تعديل</a></td>
        </tr>
      <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
  </table></div>
</div>

<p class="muted">عدد حسابات مالك العيادة النشطة: <?= e((string)$owners) ?>. الحساب الوحيد مالوش يتوقف ولا يتغيّر دوره.</p>
