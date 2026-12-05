<?php
/** @var int $dueDays @var int $minDays @var int $maxDays */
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
