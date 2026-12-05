<?php
/**
 * @var string $date @var string $dateLabel @var bool $isToday @var string $prev @var string $next
 * @var list<array<string,mixed>> $week @var list<array<string,mixed>> $items
 * @var array<string,string> $statusLabels @var bool $canWrite @var bool $showCancelled @var int $cancelledCount
 */
$nothing = $showCancelled ? 'مفيش مواعيد ملغية في اليوم ده.' : 'مفيش مواعيد في اليوم ده.';
$qs = $showCancelled ? '&show=cancelled' : '';
?>
<div class="pagehead">
  <h2>المواعيد</h2>
  <?php if ($canWrite): ?>
    <a class="btn" href="<?= e(url('/appointments/new')) ?>">+ موعد جديد</a>
  <?php endif; ?>
</div>

<div class="row filters">
  <a class="btn s sm" href="<?= e(url('/appointments?date=' . rawurlencode($prev) . $qs)) ?>">السابق</a>
  <a class="btn s sm<?= e($isToday && !$showCancelled ? ' on' : '') ?>" href="<?= e(url('/appointments' . ($showCancelled ? '?show=cancelled' : ''))) ?>">النهارده</a>
  <a class="btn s sm" href="<?= e(url('/appointments?date=' . rawurlencode($next) . $qs)) ?>">التالي</a>
  <span class="muted"><?= e($dateLabel) ?></span>
</div>

<div class="row filters">
  <?php foreach ($week as $day): ?>
    <a class="btn s sm<?= e($day['selected'] ? ' on' : '') ?>" href="<?= e(url('/appointments?date=' . rawurlencode((string)$day['date']) . $qs)) ?>"><?= e((string)$day['label']) ?> <?= e((string)$day['day']) ?> · <?= e(ar_count((int)$day['count'], 'موعد واحد', 'موعدان', 'مواعيد', 'موعد')) ?><?= e($day['today'] ? ' (اليوم)' : '') ?></a>
  <?php endforeach; ?>
  <a class="btn s sm<?= e($showCancelled ? ' on' : '') ?>" href="<?= e(url('/appointments?date=' . rawurlencode($date) . ($showCancelled ? '' : '&show=cancelled'))) ?>">ملغي · <?= e(ar_count($cancelledCount, 'موعد واحد', 'موعدان', 'مواعيد', 'موعد')) ?></a>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e($showCancelled ? 'ملغية ' : 'مواعيد ') ?><?= e($date) ?></b>
    <span class="muted"><?= e(ar_count(count($items), 'موعد واحد', 'موعدان', 'مواعيد', 'موعد')) ?></span>
  </div>
  <div class="tablewrap"><table class="stack wide">
    <thead>
      <tr><th>الوقت</th><th>العميل</th><th>الموبايل</th><th>الحيوان</th><th>الطبيب</th><th>السبب</th><th>الحالة</th><?php if ($canWrite): ?><th class="cellact">تعديل</th><th class="cellact">فحص</th><?php endif; ?></tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?>
      <tr><td colspan="<?= e($canWrite ? '9' : '7') ?>" class="empty"><?= e($nothing) ?></td></tr>
    <?php else: ?>
      <?php foreach ($items as $row): ?>
        <tr<?= e((string)$row['status'] === 'cancelled' || (string)$row['status'] === 'no_show' ? ' class="off"' : '') ?>>
          <td class="nowrap" data-label="الوقت"><?= e((string)$row['when']) ?></td>
          <td data-label="العميل">
            <a href="<?= e(url('/clients/' . (int)$row['owner_id'])) ?>"><?= e((string)$row['owner_name']) ?></a>
            <?php if ((string)$row['owner_status'] === 'inactive'): ?><span class="tag off">غير نشط</span><?php endif; ?>
          </td>
          <td class="l nowrap" data-label="الموبايل"><?= e((string)$row['phone_mobile']) ?></td>
          <td data-label="الحيوان"><?= e((string)($row['patient_name'] ?? '')) ?></td>
          <td data-label="الطبيب"><?= e((string)($row['vet_name'] ?? '')) ?></td>
          <td data-label="السبب">
            <?= e((string)($row['reason'] ?? '')) ?>
          </td>
          <?php if ($canWrite): ?>
          <td class="cellstatus" data-label="الحالة">
            <form class="statusform" method="post" action="<?= e(url('/appointments/' . (int)$row['id'] . '/status')) ?>">
              <?= e(csrf_field()) ?>
              <select name="status" aria-label="الحالة">
                <?php foreach ($statusLabels as $code => $label): ?>
                  <option value="<?= e($code) ?>"<?= e($code === (string)$row['status'] ? ' selected' : '') ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="btn s sm" type="submit">حفظ</button>
            </form>
          </td>
          <td class="cellact" data-label="تعديل">
            <a class="btn s sm" href="<?= e(url('/appointments/' . (int)$row['id'] . '/edit')) ?>">تعديل</a>
          </td>
          <?php $canStart = $canVisit && (string)($row['patient_name'] ?? '') !== '' && in_array((string)$row['status'], ['booked', 'arrived'], true); ?>
          <td class="cellact<?= e($canStart ? '' : ' noact') ?>" data-label="فحص">
            <?php if ($canStart): ?><a class="btn s sm" href="<?= e(url('/visits/new?appointment_id=' . (int)$row['id'])) ?>">ابدأ الفحص</a><?php endif; ?>
          </td>
          <?php else: ?>
          <td data-label="الحالة"><span class="tag<?= e((string)$row['status'] === 'booked' ? '' : ' off') ?>"><?= e($statusLabels[(string)$row['status']] ?? (string)$row['status']) ?></span></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
  </table></div>
</div>
