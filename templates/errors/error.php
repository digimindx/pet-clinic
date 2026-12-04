<?php
/** @var string $title @var string $text @var int $status @var ?string $ref @var ?string $debug */
?>
<div class="login-bg">
  <div class="login-card err-card">
    <p class="muted"><?= e($status) ?></p>
    <h1><?= e($title) ?></h1>
    <p><?= e($text) ?></p>
    <?php if (!empty($ref)): ?><p class="muted">رقم المرجع: <span class="l"><?= e($ref) ?></span></p><?php endif; ?>
    <?php if (!empty($debug)): ?><pre class="l debug"><?= e($debug) ?></pre><?php endif; ?>
    <a class="btn" href="<?= e(url('/')) ?>">الرئيسية</a>
  </div>
</div>
