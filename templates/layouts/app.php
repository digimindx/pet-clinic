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
// The bar names the screen on a phone, where the sidebar is a drawer and nothing else says where you are.
$themeValue = $theme === 'dark' ? 'dark' : ($theme === 'system' ? 'auto' : 'light');
$pageLabel = 'الرئيسية';
foreach ($nav as [$key, $label]) {
    if ($key === ($active ?? '')) {
        $pageLabel = $label;
    }
}
?>
<!doctype html>
<html lang="ar" dir="rtl" data-theme="<?= e($themeValue) ?>" data-accent="<?= e($accent) ?>">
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
  <div class="scrim" id="navscrim" hidden></div>
  <nav class="side" id="side" aria-label="القائمة الرئيسية">
    <div class="<?= e($hasLogo ? 'brand has-logo' : 'brand') ?>">
      <?php if ($hasLogo): ?>
        <img src="<?= e(url('/logo')) ?>" alt="<?= e($clinicName) ?>" width="160" height="46">
      <?php else: ?>
        <?= e($clinicName) ?>
      <?php endif; ?>
    </div>
    <?php foreach ($nav as [$key, $label, $perms, $path]): ?>
      <?php if ($perms !== [] && !can(...$perms)) { continue; } ?>
      <?php if ($path !== null): ?>
        <a href="<?= e(url($path)) ?>" class="<?= e($key === ($active ?? '') ? 'on' : '') ?>"<?= e($key === ($active ?? '') ? ' aria-current="page"' : '') ?>><?= e($label) ?></a>
      <?php else: ?>
        <span class="soon"><?= e($label) ?> <small>قريبًا</small></span>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <div class="main">
    <header class="top">
      <button class="navbtn" id="navbtn" type="button" aria-controls="side" aria-expanded="false" aria-label="القائمة">☰</button>
      <span class="bartitle"><?= e($pageLabel) ?></span>
      <?php if ($canSearch): ?>
        <form class="topsearch" method="get" action="<?= e(url('/clients')) ?>" role="search">
          <input type="search" name="q" class="search" placeholder="ابحث عن عميل أو حيوان أو موبايل" aria-label="بحث" maxlength="100" value="<?= e($searchQ ?? '') ?>">
        </form>
      <?php else: ?>
        <input type="search" class="search topsearch" placeholder="بحث" disabled aria-label="بحث">
      <?php endif; ?>
      <details class="bell" id="bell">
        <summary aria-label="التنبيهات">
          <span class="ico" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3.2a5.8 5.8 0 0 0-5.8 5.8c0 3.2-.8 4.6-1.7 5.6-.3.3-.1.9.4.9h14.2c.5 0 .7-.6.4-.9-.9-1-1.7-2.4-1.7-5.6A5.8 5.8 0 0 0 12 3.2z"/><path d="M9.6 18.4a2.4 2.4 0 0 0 4.8 0"/></svg></span>
          <span class="badge" id="bellcount"<?= e($notifUnread === 0 ? ' hidden' : '') ?>><?= e($notifUnread > 9 ? '9+' : (string)$notifUnread) ?></span>
        </summary>
        <div class="menu">
          <div class="nhead">
            <b>التنبيهات</b>
            <span class="muted"><?= e($notifUnread > 0 ? $notifUnread . ' جديد' : 'كله مقروء') ?></span>
          </div>
          <?php if ($notifications === []): ?>
            <div class="nempty">مفيش تنبيهات دلوقتي.</div>
          <?php else: ?>
            <?php foreach ($notifications as $n): ?>
              <a class="nitem" href="<?= e(url($n['url'])) ?>">
                <span class="sev <?= e($n['severity']) ?>" aria-hidden="true"></span>
                <span><b><?= e($n['title']) ?></b><span class="muted"><?= e($n['detail']) ?></span></span>
              </a>
            <?php endforeach; ?>
          <?php endif; ?>
          <form class="nfoot" id="bell-read" method="post" action="<?= e(url('/notifications/read')) ?>">
            <?= e(csrf_field()) ?>
            <input type="hidden" name="back" value="<?= e($backPath) ?>">
            <button class="link" type="submit">تعليم الكل كمقروء</button>
          </form>
        </div>
      </details>
      <details class="user">
        <summary><?= e($userName) ?><?php if ($roleLabel !== ''): ?> · <span class="muted"><?= e($roleLabel) ?></span><?php endif; ?> ▾</summary>
        <div class="menu">
          <a href="<?= e(url('/password/change')) ?>">تغيير كلمة المرور</a>
          <form method="post" action="<?= e(url('/logout')) ?>">
            <?= e(csrf_field()) ?>
            <button type="submit" class="link">تسجيل الخروج</button>
          </form>
          <form class="themes" method="post" action="<?= e(url('/theme')) ?>">
            <?= e(csrf_field()) ?>
            <input type="hidden" name="back" value="<?= e($backPath) ?>">
            <span class="lbl">المظهر</span>
            <?php foreach (['light' => 'فاتح', 'dark' => 'غامق', 'system' => 'تلقائي'] as $code => $label): ?>
              <button type="submit" name="theme" value="<?= e($code) ?>" class="<?= e($theme === $code ? 'on' : '') ?>"
                      aria-pressed="<?= e($theme === $code ? 'true' : 'false') ?>"><?= e($label) ?></button>
            <?php endforeach; ?>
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
