<?php
/**
 * User form: new user (with an initial password) or an existing one (role, state, reset password).
 * @var ?array<string,mixed> $user @var list<array<string,mixed>> $roles
 * @var array<string,string> $errors @var array<string,mixed> $old @var string $action
 * @var string $isOwnerRole @var bool $isMe @var bool $isOwner
 */
$value = static function (string $k) use ($user, $old): string {
    if (array_key_exists($k, $old)) {
        return (string)$old[$k];
    }
    return $user !== null ? (string)($user[$k] ?? '') : '';
};
$isNew = $user === null;
$me = isset($isMe) && $isMe === true;
$owner = isset($isOwner) && $isOwner === true;
$selectedRole = $value('role_id');
$active = array_key_exists('active', $old) ? (string)$old['active'] === '1' : ($isNew ? true : (int)($user['active'] ?? 1) === 1);
?>
<div class="pagehead">
  <h2><?= e($isNew ? 'مستخدم جديد' : 'تعديل المستخدم') ?></h2>
  <a class="btn s" href="<?= e(url('/settings/users')) ?>">رجوع للمستخدمين</a>
</div>

<?php if (!$isNew): ?>
  <p class="muted">اسم المستخدم: <span class="l"><?= e($user['username']) ?></span> · رقم الحساب <?= e((string)(int)$user['id']) ?><?php if ($owner): ?> · مالك العيادة<?php endif; ?></p>
<?php endif; ?>

<form class="card form" method="post" action="<?= e($action) ?>">
  <?= e(csrf_field()) ?>

  <div class="grid">
    <?php if ($isNew): ?>
      <div>
        <label for="username">اسم المستخدم <span class="req">*</span></label>
        <input id="username" name="username" class="in l" type="text" dir="ltr" maxlength="64" required
               autocapitalize="none" spellcheck="false" value="<?= e($value('username')) ?>">
        <div class="hint">حروف إنجليزية صغيرة وأرقام ونقطة وشرطة، من 3 لـ 64 حرفًا. مش بيتغيّر بعد الإنشاء.</div>
        <?php if (isset($errors['username'])): ?><div class="field-err"><?= e($errors['username']) ?></div><?php endif; ?>
      </div>
    <?php endif; ?>
    <div>
      <label for="display_name">الاسم الظاهر <span class="req">*</span></label>
      <input id="display_name" name="display_name" class="in" type="text" maxlength="100" required
             value="<?= e($value('display_name')) ?>">
      <div class="hint">الاسم اللي بيظهر في الشريط العلوي وسجل التدقيق.</div>
      <?php if (isset($errors['display_name'])): ?><div class="field-err"><?= e($errors['display_name']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="grid">
    <div>
      <label for="email">البريد الإلكتروني</label>
      <input id="email" name="email" class="in l" type="email" dir="ltr" maxlength="255" value="<?= e($value('email')) ?>">
      <?php if (isset($errors['email'])): ?><div class="field-err"><?= e($errors['email']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="role_id">الدور <span class="req">*</span></label>
      <select id="role_id" name="role_id" class="in" required <?= e($me ? 'disabled' : '') ?>>
        <option value="">— اختر —</option>
        <?php foreach ($roles as $r): ?>
          <option value="<?= e((string)(int)$r['id']) ?>" <?= e($selectedRole === (string)(int)$r['id'] ? 'selected' : '') ?>><?= e($r['name_ar']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if ($me): ?>
        <input type="hidden" name="role_id" value="<?= e($selectedRole) ?>">
        <div class="hint">مش مسموح تغيّر دورك بنفسك.</div>
      <?php endif; ?>
      <?php if (isset($errors['role_id'])): ?><div class="field-err"><?= e($errors['role_id']) ?></div><?php endif; ?>
    </div>
  </div>

  <?php if (!$isNew): ?>
    <label class="check">
      <input type="checkbox" name="active" value="1" <?= e($active ? 'checked' : '') ?> <?= e($me ? 'disabled' : '') ?>>
      الحساب نشط (لو شلت العلامة، المستخدم مايقدرش يدخل وأي جلسة مفتوحة له بتتقفل)
    </label>
    <?php if ($me): ?><input type="hidden" name="active" value="1"><?php endif; ?>
    <?php if ($owner && (int)($user['active'] ?? 1) === 1): ?>
      <div class="hint">ده حساب مالك العيادة. لو كان الوحيد النشط، مش هينفع يتوقف ولا يتغيّر دوره.</div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if ($isNew): ?>
    <div class="grid">
      <div>
        <label for="password">كلمة المرور الأولية <span class="req">*</span></label>
        <input id="password" name="password" class="in l" type="password" dir="ltr" autocomplete="new-password"
               minlength="12" maxlength="1024" required>
        <div class="hint">12 حرفًا على الأقل. المستخدم لازم يغيّرها عند أول دخول.</div>
      </div>
      <div>
        <label for="password_confirm">تأكيد كلمة المرور <span class="req">*</span></label>
        <input id="password_confirm" name="password_confirm" class="in l" type="password" dir="ltr" autocomplete="new-password"
               minlength="12" maxlength="1024" required>
        <?php if (isset($errors['password'])): ?><div class="field-err"><?= e($errors['password']) ?></div><?php endif; ?>
        <?php if (isset($errors['password_confirm'])): ?><div class="field-err"><?= e($errors['password_confirm']) ?></div><?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <button type="submit" class="btn">حفظ</button>
</form>

<?php if (!$isNew && !$me): ?>
  <form class="card form" method="post" action="<?= e(url('/settings/users/' . (int)$user['id'] . '/password')) ?>">
    <?= e(csrf_field()) ?>
    <div class="sechead"><b>إعادة تعيين كلمة المرور</b></div>
    <p class="muted">بتحط كلمة مرور مؤقتة، والمستخدم لازم يغيّرها عند أول دخول. أي جلسة مفتوحة له بتتقفل حالًا.</p>
    <div class="grid">
      <div>
        <label for="new_password">كلمة المرور المؤقتة <span class="req">*</span></label>
        <input id="new_password" name="password" class="in l" type="password" dir="ltr" autocomplete="new-password"
               minlength="12" maxlength="1024" required>
      </div>
      <div>
        <label for="new_password_confirm">تأكيد كلمة المرور <span class="req">*</span></label>
        <input id="new_password_confirm" name="password_confirm" class="in l" type="password" dir="ltr" autocomplete="new-password"
               minlength="12" maxlength="1024" required>
        <?php if (isset($errors['password'])): ?><div class="field-err"><?= e($errors['password']) ?></div><?php endif; ?>
        <?php if (isset($errors['password_confirm'])): ?><div class="field-err"><?= e($errors['password_confirm']) ?></div><?php endif; ?>
      </div>
    </div>
    <button type="submit" class="btn">تعيين كلمة المرور</button>
  </form>
<?php endif; ?>
