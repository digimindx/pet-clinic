<?php
/**
 * @var list<array<string,mixed>> $items
 * @var array<string,int> $counts
 * @var int $days @var string $q @var string $filter @var bool $canContact
 * @var array<string,string> $outcomeLabels @var string $clinicTz
 */
$chip = static function (string $code, string $label, int $n) use ($filter, $q): string {
    $href = '/follow-ups/vaccinations?filter=' . $code . ($q !== '' ? '&q=' . rawurlencode($q) : '');
    return '<a class="btn s sm' . ($filter === $code ? ' on' : '') . '" href="' . e(url($href)) . '">'
        . e($label) . ' · ' . e((string)$n) . '</a>';
};
$chips = [
    $chip('all', 'الكل', $counts['all']),
    $chip('overdue', 'متأخر', $counts['overdue']),
    $chip('soon', 'قريب', $counts['soon']),
    $chip('pending', 'لسه مااتواصلناش', $counts['pending']),
    $chip('contacted', 'تم التواصل', $counts['contacted']),
];
$nothing = $q !== ''
    ? 'مفيش نتائج بالبحث ده.'
    : 'مفيش حيوانات مستحقة في النافذة الحالية.';
?>
<div class="pagehead">
  <h2>متابعة التطعيمات</h2>
  <span class="muted">الاستحقاق خلال <?= e((string)$days) ?> يوم أو فات، محسوب من آخر جرعة مسجلة لكل تطعيم.</span>
</div>

<form class="toolbar" method="get" action="<?= e(url('/follow-ups/vaccinations')) ?>" role="search">
  <input class="in" type="search" name="q" value="<?= e($q) ?>" maxlength="100"
         placeholder="اسم الحيوان، العميل، أو الموبايل" aria-label="بحث">
  <?php if ($filter !== 'all'): ?><input type="hidden" name="filter" value="<?= e($filter) ?>"><?php endif; ?>
  <button class="btn s" type="submit">بحث</button>
  <?php if ($q !== ''): ?><a class="btn s" href="<?= e(url('/follow-ups/vaccinations?filter=' . rawurlencode($filter))) ?>">إلغاء البحث</a><?php endif; ?>
</form>

<div class="row filters">
  <?php foreach ($chips as $chipHtml): ?><?= e(raw($chipHtml)) ?><?php endforeach; ?>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e($nothing === 'مفيش نتائج بالبحث ده.' ? 'نتائج البحث' : 'المستحق') ?></b>
    <span class="muted"><?= e(ar_count(count($items), 'تطعيم واحد', 'تطعيمان', 'تطعيمات', 'تطعيم')) ?></span>
  </div>
  <div class="tablewrap"><table class="stack fu">
    <thead>
      <tr><th>الحيوان</th><th>العميل</th><th>الموبايل</th><th>التطعيم</th><th>آخر جرعة</th><th>الاستحقاق</th><th>آخر تواصل</th><?php if ($canContact): ?><th>تسجيل تواصل</th><th class="cellact">حجز موعد</th><?php endif; ?></tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?>
      <tr><td colspan="<?= e($canContact ? '9' : '7') ?>" class="empty"><?= e($nothing) ?></td></tr>
    <?php else: ?>
      <?php foreach ($items as $row): ?>
        <?php
          $left = (int)$row['days_left'];
          $contact = $row['contact'] ?? null;
          $n = abs($left);
          $word = ar_count($n, 'يوم واحد', 'يومين', 'أيام', 'يوم');
          $when = $left < 0 ? 'متأخر ' . $word : ($left === 0 ? 'النهارده' : 'خلال ' . $word);
        ?>
        <tr<?= e((string)$row['owner_status'] === 'inactive' ? ' class="off"' : '') ?>>
          <td data-label="الحيوان"><?= e($row['patient_name']) ?></td>
          <td data-label="العميل">
            <a href="<?= e(url('/clients/' . (int)$row['owner_id'])) ?>"><?= e($row['full_name']) ?></a>
            <?php if ((string)$row['owner_status'] === 'inactive'): ?><span class="tag off">غير نشط</span><?php endif; ?>
          </td>
          <td data-label="الموبايل"><a class="callbtn" href="tel:<?= e($row['phone_mobile']) ?>"><span class="ico" aria-hidden="true">☎</span><?= e($row['phone_mobile']) ?></a></td>
          <td data-label="التطعيم"><?= e($row['vaccine_name']) ?></td>
          <td class="nowrap" data-label="آخر جرعة"><?= e((string)$row['given_on']) ?></td>
          <td class="nowrap" data-label="الاستحقاق">
            <?= e((string)$row['next_due_on']) ?>
            <div><span class="tag<?= e($left < 0 ? ' off' : '') ?>"><?= e($when) ?></span></div>
          </td>
          <td data-label="آخر تواصل">
            <?php if ($contact === null): ?>
              <span class="muted">مفيش</span>
            <?php else: ?>
              <?= e($outcomeLabels[(string)$contact['outcome']] ?? (string)$contact['outcome']) ?>
              <div class="muted"><?= e((string)$contact['display_name']) ?> · <?= e(ar_datetime((string)$contact['contacted_at'], $clinicTz)) ?></div>
              <?php if (!empty($contact['note'])): ?><div class="muted"><?= e(str_cut((string)$contact['note'], 60)) ?></div><?php endif; ?>
            <?php endif; ?>
          </td>
          <?php if ($canContact): ?>
          <td class="cellform" data-label="تسجيل تواصل">
            <div class="rowactions col">
            <form class="contactform" method="post" action="<?= e(url('/follow-ups/vaccinations/contact')) ?>">
              <?= e(csrf_field()) ?>
              <input type="hidden" name="patient_id" value="<?= e((string)(int)$row['patient_id']) ?>">
              <input type="hidden" name="vaccine" value="<?= e($row['vaccine_name']) ?>">
              <select name="outcome" aria-label="نتيجة التواصل">
                <?php foreach ($outcomeLabels as $code => $label): ?>
                  <option value="<?= e($code) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
              <input class="in" type="text" name="note" maxlength="500" placeholder="ملاحظة (اختياري)" aria-label="ملاحظة">
              <button class="btn s sm" type="submit">تم التواصل</button>
            </form>
            </div>
          </td>
          <td class="cellact" data-label="حجز موعد">
            <?php if (can('appointment.write')): ?>
              <a class="btn s sm" href="<?= e(url('/appointments/new?owner_id=' . (int)$row['owner_id'] . '&patient_id=' . (int)$row['patient_id'])) ?>">حجز موعد</a>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
  </table></div>
</div>
