<?php
/**
 * الروشتة: مستند A5 مستقل، من غير أي تنقّل أو شريط جانبي، وبيتطبع على ورق أبيض في أي مظهر.
 * ترتيبه: هوية العيادة (الشعار أو الاسم) واسم الطبيب المسؤول، بيانات مختصرة للعميل والحيوان،
 * مربع التشخيص، جدول الأدوية (الاسم والجرعة، وعمود «وصف» لما فيه حقن في العيادة)، وتاريخ المتابعة.
 *
 * @var string $clinicName @var bool $hasLogo @var string $doctor @var array<string,mixed> $visit
 * @var string $diagnosis @var list<array<string,mixed>> $meds @var bool $injected
 * @var string $when @var string $followUp @var string $age @var string $sex
 */
$weight = $visit['weight_g'] === null ? '' : number_format((int)$visit['weight_g'] / 1000, 2, '.', '') . ' كجم';
$cols = $injected ? 3 : 2;
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title ?? 'روشتة') ?></title>
<link rel="stylesheet" href="<?= e(asset('prescription.css')) ?>">
</head>
<body class="rx">
<div class="rx-toolbar">
  <button class="rx-go" type="button" data-rx>اطبع الروشتة</button>
  <span>مقاس A5 · بتتطبع على ورق أبيض</span>
</div>

<div class="rxsheet">
  <header class="rxhead">
    <div class="rxident">
      <?php if ($hasLogo): ?>
        <img class="rxlogo" src="<?= e(url('/logo')) ?>" alt="<?= e($clinicName) ?>">
      <?php else: ?>
        <div class="rxclinic"><?= e($clinicName) ?></div>
      <?php endif; ?>
      <?php if ($doctor !== ''): ?><div class="rxdoc"><?= e($doctor) ?></div><?php endif; ?>
    </div>
    <div class="rxdate"><?= e($when) ?></div>
  </header>

  <section class="rxpatient">
    <div class="rxrow">
      <span class="k">العميل</span>
      <span class="v"><?= e((string)$visit['owner_name']) ?></span>
      <?php if ((string)($visit['owner_phone'] ?? '') !== ''): ?>
        <span class="rxphone"><?= e((string)$visit['owner_phone']) ?></span>
      <?php endif; ?>
    </div>
    <div class="rxrow">
      <span class="k">الحيوان</span>
      <span class="v"><?= e((string)$visit['patient_name']) ?></span>
      <span class="rxmeta">
        <?= e((string)($visit['species_name'] ?? '')) ?>
        <?php if ($sex !== ''): ?> · <?= e($sex) ?><?php endif; ?>
        <?php if ($age !== ''): ?> · <?= e($age) ?><?php endif; ?>
        <?php if ($weight !== ''): ?> · <?= e($weight) ?><?php endif; ?>
      </span>
    </div>
  </section>

  <section class="rxdx">
    <div class="rxlabel">تشخيص الحالة</div>
    <div class="rxdxtext"><?= e($diagnosis) ?></div>
  </section>

  <table class="rxmeds">
    <thead>
      <tr>
        <th class="c-name">اسم الدواء</th>
        <th class="c-dose">الجرعة</th>
        <?php if ($injected): ?><th class="c-note">وصف</th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
      <?php if ($meds === []): ?>
        <tr><td colspan="<?= e((string)$cols) ?>" class="rxempty">لا توجد أدوية مكتوبة.</td></tr>
      <?php else: ?>
        <?php foreach ($meds as $m): ?>
          <tr>
            <td class="c-name"><?= e((string)$m['drug_name']) ?></td>
            <td class="c-dose"><?= e((string)($m['dose'] ?? '')) ?></td>
            <?php if ($injected): ?>
              <td class="c-note"><?= e((int)($m['injected_in_clinic'] ?? 0) === 1 ? 'تم الحقن في العيادة' : '') ?></td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>

  <?php if ($followUp !== ''): ?>
    <div class="rxfollow">المتابعة: <b><?= e($followUp) ?></b></div>
  <?php endif; ?>

  <footer class="rxfoot">
    <span><?= e($clinicName) ?></span>
  </footer>
</div>
<script src="<?= e(asset('prescription.js')) ?>"></script>
</body>
</html>
