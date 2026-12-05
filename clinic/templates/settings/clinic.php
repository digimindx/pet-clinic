<?php
/** @var int $dueDays @var int $minDays @var int $maxDays @var string $accent @var array<string,string> $palettes @var string $logoFile */
?>
<div class="pagehead">
  <h2>الإعدادات</h2>
</div>

<div class="card">
  <div class="cardhead"><b>متابعة التطعيمات</b></div>
  <form method="post" action="<?= e(url('/settings')) ?>" class="toolbar">
    <?= e(csrf_field()) ?>
    <label for="due-days">نافذة المتابعة (أيام)</label>
    <input class="in" id="due-days" type="number" name="vaccination_due_days" min="<?= e((string)$minDays) ?>"
           max="<?= e((string)$maxDays) ?>" step="1" required value="<?= e((string)$dueDays) ?>">
    <button class="btn s" type="submit">حفظ</button>
  </form>
  <p class="muted">
    الحيوان بيظهر في «متابعة التطعيمات» لما يكون استحقاق التطعيم خلال الرقم ده من الأيام أو يكون فات.
    القيمة الافتراضية <?= e('7') ?> أيام، والمسموح من <?= e((string)$minDays) ?> إلى <?= e((string)$maxDays) ?>.
  </p>
</div>

<div class="card">
  <div class="cardhead"><b>لون العيادة</b></div>
  <p class="muted">
    اللون ده بيمشي على كل المستخدمين. الوضع الفاتح والغامق لكل مستخدم لوحده من قائمة اسمه فوق، واللون بيفضل زي ما هو في الحالتين.
  </p>
  <form method="post" action="<?= e(url('/settings/accent')) ?>">
    <?= e(csrf_field()) ?>
    <div class="swatches">
      <?php foreach ($palettes as $code => $label): ?>
        <label class="swatch">
          <input type="radio" name="accent" value="<?= e($code) ?>"<?= e($accent === $code ? ' checked' : '') ?>>
          <span class="dot" data-accent="<?= e($code) ?>" aria-hidden="true"></span>
          <span><?= e($label) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <button class="btn s" type="submit">حفظ اللون</button>
  </form>
</div>

<div class="card">
  <div class="cardhead"><b>شعار العيادة</b></div>
  <p class="muted">
    صورة PNG أو JPG أو WebP، أقصى حجم 1 ميجابايت وأقصى عرض/ارتفاع 2400 بكسل. الشعار بياخد مكان اسم العيادة في القايمة.
    النوع بيتحقق من محتوى الملف نفسه، والصورة بتتخزن بره المجلد العام وبتتقدّم من مسار محمي.
  </p>
  <?php if ($logoFile !== ''): ?>
    <div class="logopreview"><img src="<?= e(url('/logo')) ?>" alt="شعار العيادة الحالي" width="160"></div>
  <?php endif; ?>
  <form method="post" action="<?= e(url('/settings/logo')) ?>" enctype="multipart/form-data" class="toolbar">
    <?= e(csrf_field()) ?>
    <input class="in" type="file" name="logo" accept="image/png,image/jpeg,image/webp" aria-label="ملف الشعار">
    <button class="btn s" type="submit" name="logo_action" value="save">رفع الشعار</button>
    <?php if ($logoFile !== ''): ?>
      <button class="btn s" type="submit" name="logo_action" value="remove">إزالة الشعار</button>
    <?php endif; ?>
  </form>
</div>
