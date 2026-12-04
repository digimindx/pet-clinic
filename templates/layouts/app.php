<?php
/** @var string $title @var string $clinicName @var string $userName @var string $roleLabel @var string $active */
$nav = [
    // [key, label, permissions that make it visible (empty = everyone), built?]
    ['dashboard', 'الرئيسية', [], true],
    ['clients', 'العملاء والحيوانات', ['owner.read', 'patient.read'], false],
    ['appointments', 'المواعيد', ['appointment.read'], false],
    ['visits', 'الفحوصات', ['visit.read'], false],
    ['stock', 'المخزون', ['stock.read'], false],
    ['invoices', 'الفواتير', ['invoice.read'], false],
    ['reports', 'التقارير', ['report.view'], false],
    ['settings', 'الإعدادات', ['settings.manage'], false],
];
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> | <?= e($clinicName) ?></title>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
</head>
<body>
<div class="app">
  <nav class="side" aria-label="القائمة الرئيسية">
    <div class="brand"><?= e($clinicName) ?></div>
    <?php foreach ($nav as [$key, $label, $perms, $built]): ?>
      <?php if ($perms !== [] && !can(...$perms)) { continue; } ?>
      <?php if ($built): ?>
        <a href="<?= e(url('/')) ?>" class="<?= e($key === ($active ?? '') ? 'on' : '') ?>"><?= e($label) ?></a>
      <?php else: ?>
        <span class="soon"><?= e($label) ?> <small>قريبًا</small></span>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <div class="main">
    <header class="top">
      <input type="search" class="search" placeholder="البحث عن عميل أو حيوان أو موبايل (قريبًا)" disabled aria-label="بحث">
      <details class="user">
        <summary><?= e($userName) ?><?php if ($roleLabel !== ''): ?> · <span class="muted"><?= e($roleLabel) ?></span><?php endif; ?> ▾</summary>
        <div class="menu">
          <a href="<?= e(url('/password/change')) ?>">تغيير كلمة المرور</a>
          <form method="post" action="<?= e(url('/logout')) ?>">
            <?= e(csrf_field()) ?>
            <button type="submit" class="link">تسجيل الخروج</button>
          </form>
        </div>
      </details>
    </header>
    <main class="content">
      <?php if (!empty($notice)): ?><div class="alert ok" role="status"><?= e($notice) ?></div><?php endif; ?>
      <?= e($content) ?>
    </main>
  </div>
</div>
</body>
</html>
