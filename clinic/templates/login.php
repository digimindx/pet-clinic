<?php
/** @var string $clinicName @var array<string,string> $errors @var array<string,string> $old @var ?string $error @var ?string $notice */
?>
<div class="login-bg">
  <form class="login-card" method="post" action="<?= e(url('/login')) ?>" autocomplete="on">
    <h1><?= e($clinicName) ?></h1>
    <p class="muted sub">سجّل الدخول للمتابعة</p>
    <?= e(csrf_field()) ?>
    <?php if (!empty($notice)): ?><div class="alert ok" role="status"><?= e($notice) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert err" role="alert"><?= e($error) ?></div><?php endif; ?>
    <label for="username">اسم المستخدم</label>
    <input id="username" name="username" type="text" dir="ltr" class="in" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="64" required autofocus value="<?= e($old['username'] ?? '') ?>">
    <?php if (isset($errors['username'])): ?><div class="field-err"><?= e($errors['username']) ?></div><?php endif; ?>
    <label for="password">كلمة المرور</label>
    <input id="password" name="password" type="password" dir="ltr" class="in" autocomplete="current-password" maxlength="1024" required>
    <?php if (isset($errors['password'])): ?><div class="field-err"><?= e($errors['password']) ?></div><?php endif; ?>
    <button type="submit" class="btn block">دخول</button>
  </form>
</div>
