<?php
/**
 * @var list<array<string,mixed>> $rows
 * @var int $total @var string $q @var int $page @var int $pages @var bool $canWrite @var string $clinicTz
 * @var string $status @var array{active:int,inactive:int} $counts
 */
$pageUrl = static function (int $p) use ($q): string {
    return url('/clients?q=' . rawurlencode($q) . '&page=' . $p);
};
$heading = $q !== '' ? 'نتائج البحث' : 'كل العملاء';
$nothing = $q !== ''
    ? 'مفيش نتائج بالبحث ده. جرّب رقم موبايل، أو جزء من اسم العميل أو الحيوان.'
    : 'لسه مفيش عملاء مسجّلين. ابدأ بإضافة عميل.';
?>
<div class="pagehead">
  <h2>العملاء والحيوانات</h2>
  <?php if ($canWrite): ?><a class="btn" href="<?= e(url('/clients/new')) ?>">+ عميل جديد</a><?php endif; ?>
</div>

<form class="toolbar" method="get" action="<?= e(url('/clients')) ?>" role="search">
  <input class="in" type="search" name="q" value="<?= e($q) ?>" maxlength="100"
         placeholder="اسم العميل، الموبايل، أو اسم الحيوان" aria-label="بحث">
  <?php if ($status !== 'all'): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
  <button class="btn s" type="submit">بحث</button>
  <a class="btn s" href="<?= e(url('/clients/export?status=' . rawurlencode($status) . ($q !== '' ? '&q=' . rawurlencode($q) : ''))) ?>">تصدير CSV</a>
  <?php if ($q !== ''): ?><a class="btn s" href="<?= e(url('/clients?status=' . rawurlencode($status))) ?>">إلغاء البحث</a><?php endif; ?>
</form>

<div class="row filters">
  <?php foreach ([['all', 'الكل'], ['active', 'نشط'], ['inactive', 'غير نشط']] as [$code, $label]): ?>
    <?php
      $n = $code === 'all' ? $counts['active'] + $counts['inactive'] : $counts[$code];
      $href = '/clients?status=' . $code . ($q !== '' ? '&q=' . rawurlencode($q) : '');
    ?>
    <a class="btn s sm<?= e($status === $code ? ' on' : '') ?>" href="<?= e(url($href)) ?>"><?= e($label) ?> · <?= e((string)$n) ?></a>
  <?php endforeach; ?>
  <span class="muted">العملاء غير النشطين مش محذوفين: بيانهم كاملة وبيظهروا في البحث.</span>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e($heading) ?></b>
    <span class="muted"><?= e(ar_count($total, 'عميل واحد', 'عميلان', 'عملاء', 'عميل')) ?></span>
  </div>
  <div class="tablewrap"><table class="stack">
    <thead><tr><th>العميل</th><th>الموبايل</th><th>الحيوانات</th><th>آخر زيارة</th><th></th></tr></thead>
    <tbody>
    <?php if ($rows === []): ?>
      <tr><td colspan="5" class="empty"><?= e($nothing) ?></td></tr>
    <?php else: ?>
      <?php foreach ($rows as $row): ?>
        <tr<?= e((string)$row['status'] === 'inactive' ? ' class="off"' : '') ?>>
          <td data-label="العميل">
            <a href="<?= e(url('/clients/' . (int)$row['id'])) ?>"><?= e($row['full_name']) ?></a>
            <?php if ((string)$row['status'] === 'inactive'): ?><span class="tag off">غير نشط</span><?php endif; ?>
            <?php if (!empty($row['address'])): ?>
              <div class="muted"><?= e(str_cut((string)$row['address'], 60)) ?></div>
            <?php endif; ?>
          </td>
          <td class="l" data-label="الموبايل"><?= e($row['phone_mobile']) ?></td>
          <td data-label="الحيوانات"><?= e((string)(int)$row['animal_count']) ?></td>
          <td data-label="آخر زيارة"><?= e(dt_local($row['last_visit_at'] !== null ? (string)$row['last_visit_at'] : null, $clinicTz)) ?></td>
          <td class="end"><a class="btn s sm" href="<?= e(url('/clients/' . (int)$row['id'])) ?>">فتح</a></td>
        </tr>
      <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
  </table></div>

  <?php if ($pages > 1): ?>
    <div class="pager">
      <?php if ($page > 1): ?><a class="btn s sm" href="<?= e($pageUrl($page - 1)) ?>">السابق</a><?php endif; ?>
      <span class="muted">صفحة <?= e((string)$page) ?> من <?= e((string)$pages) ?></span>
      <?php if ($page < $pages): ?><a class="btn s sm" href="<?= e($pageUrl($page + 1)) ?>">التالي</a><?php endif; ?>
    </div>
  <?php endif; ?>
</div>
