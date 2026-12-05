<?php
/**
 * @var string $date @var string $dateLabel @var bool $isToday @var string $prev @var string $next
 * @var list<array<string,mixed>> $week @var list<array<string,mixed>> $items
 * @var array<string,string> $statusLabels @var bool $canWrite
 */
$nothing = 'مفيش مواعيد في اليوم ده.';
?>
<div class="pagehead">
  <h2>المواعيد</h2>
  <?php if ($canWrite): ?>
    <a class="btn" href="<?= e(url('/appointments/new')) ?>">+ موعد جديد</a>
  <?php endif; ?>
</div>

<div class="row filters">
  <a class="btn s sm" href="<?= e(url('/appointments?date=' . rawurlencode($prev))) ?>">السابق</a>
  <a class="btn s sm<?= e($isToday ? ' on' : '') ?>" href="<?= e(url('/appointments')) ?>">النهارده</a>
  <a class="btn s sm" href="<?= e(url('/appointments?date=' . rawurlencode($next))) ?>">التالي</a>
  <span class="muted"><?= e($dateLabel) ?></span>
</div>

<div class="row filters">
  <?php foreach ($week as $day): ?>
    <a class="btn s sm<?= e($day['selected'] ? ' on' : '') ?>" href="<?= e(url('/appointments?date=' . rawurlencode((string)$day['date']))) ?>"><?= e((string)$day['label']) ?> <?= e((string)$day['day']) ?> · <?= e(ar_count((int)$day['count'], 'موعد واحد', 'موعدان', 'مواعيد', 'موعد')) ?><?= e($day['today'] ? ' (اليوم)' : '') ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <div class="cardhead">
    <b>مواعيد <?= e($date) ?></b>
    <span class="muted"><?= e(ar_count(count($items), 'موعد واحد', 'موعدان', 'مواعيد', 'موعد')) ?></span>
  </div>
  <table>
    <thead>
      <tr><th>الوقت</th><th>العميل</th><th>الموبايل</th><th>الحيوان</th><th>الطبيب</th><th>السبب</th><th>الحالة</th><?php if ($canWrite): ?><th>تغيير الحالة</th><?php endif; ?></tr>
    </thead>
    <tbody>
    <?php if ($items === []): ?>
      <tr><td colspan="<?= e($canWrite ? '8' : '7') ?>" class="empty"><?= e($nothing) ?></td></tr>
    <?php else: ?>
      <?php foreach ($items as $row): ?>
        <tr<?= e((string)$row['status'] === 'cancelled' || (string)$row['status'] === 'no_show' ? ' class="off"' : '') ?>>
          <td class="nowrap"><?= e((string)$row['when']) ?></td>
          <td>
            <a href="<?= e(url('/clients/' . (int)$row['owner_id'])) ?>"><?= e((string)$row['owner_name']) ?></a>
            <?php if ((string)$row['owner_status'] === 'inactive'): ?><span class="tag off">غير نشط</span><?php endif; ?>
          </td>
          <td class="l nowrap"><?= e((string)$row['phone_mobile']) ?></td>
          <td><?= e((string)($row['patient_name'] ?? '')) ?></td>
          <td><?= e((string)($row['vet_name'] ?? '')) ?></td>
          <td><?= e((string)($row['reason'] ?? '')) ?></td>
          <td><span class="tag<?= e((string)$row['status'] === 'booked' ? '' : ' off') ?>"><?= e($statusLabels[(string)$row['status']] ?? (string)$row['status']) ?></span></td>
          <?php if ($canWrite): ?>
          <td>
            <form method="post" action="<?= e(url('/appointments/' . (int)$row['id'] . '/status')) ?>">
              <?= e(csrf_field()) ?>
              <select name="status" aria-label="الحالة">
                <?php foreach ($statusLabels as $code => $label): ?>
                  <option value="<?= e($code) ?>"<?= e($code === (string)$row['status'] ? ' selected' : '') ?>><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
              <button class="btn s sm" type="submit">حفظ</button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
  </table>
</div>
