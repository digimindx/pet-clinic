<?php
/** @var bool $forced @var array<string,string> $errors @var ?string $error @var int $minLength */
?>
<h2>تغيير كلمة المرور</h2>
<?php if ($forced): ?><div class="alert warn" role="alert">يجب تغيير كلمة المرور قبل المتابعة.</div><?php endif; ?>
<?php if (!empty($error)): ?><div class="alert err" role="alert"><?= e($error) ?></div><?php endif; ?>
<form class="card form" method="post" action="<?= e(url('/password/change')) ?>">
  <?= e(csrf_field()) ?>
  <label for="current_password">كلمة المرور الحالية</label>
  <input id="current_password" name="current_password" type="password" dir="ltr" class="in" autocomplete="current-password" required>
  <?php if (isset($errors['current_password'])): ?><div class="field-err"><?= e($errors['current_password']) ?></div><?php endif; ?>
  <label for="new_password">كلمة المرور الجديدة (<?= e($minLength) ?> أحرف على الأقل)</label>
  <input id="new_password" name="new_password" type="password" dir="ltr" class="in" autocomplete="new-password" minlength="<?= e($minLength) ?>" required>
  <?php if (isset($errors['new_password'])): ?><div class="field-err"><?= e($errors['new_password']) ?></div><?php endif; ?>
  <label for="new_password_confirm">تأكيد كلمة المرور الجديدة</label>
  <input id="new_password_confirm" name="new_password_confirm" type="password" dir="ltr" class="in" autocomplete="new-password" required>
  <?php if (isset($errors['new_password_confirm'])): ?><div class="field-err"><?= e($errors['new_password_confirm']) ?></div><?php endif; ?>
  <button type="submit" class="btn">حفظ</button>
</form>
