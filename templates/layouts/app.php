<?php
/** @var string $title @var string $clinicName @var string $userName @var string $roleLabel @var string $active */
// [key, label, permissions that make it visible (empty = everyone), path (null = not built yet)]
$nav = [
    ['dashboard', 'الرئيسية', [], '/'],
    ['clients', 'العملاء والحيوانات', ['owner.read', 'patient.read'], '/clients'],
    ['followups', 'متابعة التطعيمات', ['patient.read', 'vaccination.write'], '/follow-ups/vaccinations'],
    ['appointments', 'المواعيد', ['appointment.read'], '/appointments'],
    ['visits', 'الفحوصات', ['visit.read'], null],
    ['stock', 'المخزون', ['stock.read'], null],
    ['invoices', 'الفواتير', ['invoice.read'], null],
    ['reports', 'التقارير', ['report.view'], null],
    ['users', 'المستخدمون', ['user.manage'], '/settings/users'],
    ['roles', 'الأدوار والصلاحيات', ['user.manage'], '/settings/roles'],
    ['settings', 'الإعدادات', ['settings.manage'], '/settings'],
];
$canSearch = can('owner.read', 'patient.read');
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title) ?> | <?= e($clinicName) ?></title>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<script src="<?= e(asset('app.js')) ?>" defer></script>
</head>
<body>
<div class="app">
  <nav class="side" aria-label="القائمة الرئيسية">
    <div class="brand"><?= e($clinicName) ?></div>
    <?php foreach ($nav as [$key, $label, $perms, $path]): ?>
      <?php if ($perms !== [] && !can(...$perms)) { continue; } ?>
      <?php if ($path !== null): ?>
        <a href="<?= e(url($path)) ?>" class="<?= e($key === ($active ?? '') ? 'on' : '') ?>"><?= e($label) ?></a>
      <?php else: ?>
        <span class="soon"><?= e($label) ?> <small>قريبًا</small></span>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <div class="main">
    <header class="top">
      <?php if ($canSearch): ?>
        <form class="topsearch" method="get" action="<?= e(url('/clients')) ?>" role="search">
          <input type="search" name="q" class="search" placeholder="ابحث عن عميل أو حيوان أو موبايل" aria-label="بحث" maxlength="100" value="<?= e($searchQ ?? '') ?>">
        </form>
      <?php else: ?>
        <input type="search" class="search" placeholder="بحث" disabled aria-label="بحث">
      <?php endif; ?>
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
