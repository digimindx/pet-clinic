<?php
/**
 * One animal card, printed from clients/show.php. Uses $a from that loop plus the page variables:
 * @var array<string,mixed> $a
 * @var array<int,list<array<string,mixed>>> $visits
 * @var string $clinicTz @var bool $canWriteAnimal @var bool $canVisit @var int $visitsPerAnimal
 */
$animal = $a;
$rows = $visits[(int)$animal['id']] ?? [];
$sexLabel = ['male' => 'ذكر', 'female' => 'أنثى', 'unknown' => 'غير محدد'][(string)$animal['sex']] ?? '—';
$breed = $animal['breed_ar'] !== null ? (string)$animal['breed_ar'] : (string)($animal['breed_text'] ?? '');
$speciesText = (string)$animal['species_ar'] . ($breed !== '' ? ' · ' . $breed : '');
$sexText = $sexLabel . ((int)$animal['neutered'] === 1 ? ' · معقّم' : '');
$birthText = $animal['birth_date'] !== null ? (string)$animal['birth_date'] : '—';
$ageText = ar_age($animal['birth_date'] !== null ? (string)$animal['birth_date'] : null, (int)$animal['birth_date_approx'] === 1);
$coatText = (string)($animal['coat_ar'] ?? '—') . ($animal['color'] !== null ? ' · ' . (string)$animal['color'] : '');
$weight = static function (mixed $g): string {
    if ($g === null) {
        return '—';
    }
    return rtrim(rtrim(number_format((int)$g / 1000, 3, '.', ''), '0'), '.') . ' كجم';
};
?>
<section class="card animal" id="animal-<?= e((string)(int)$animal['id']) ?>">
  <div class="cardhead">
    <b><?= e($animal['name']) ?></b>
    <span class="tags">
      <?php if ($animal['deceased_on'] !== null): ?>
        <span class="tag d">متوفى · <?= e((string)$animal['deceased_on']) ?></span>
      <?php endif; ?>
      <span class="tag"><?= e($speciesText) ?></span>
    </span>
    <?php if ($canWriteAnimal): ?>
      <a class="btn s sm" href="<?= e(url('/animals/' . (int)$animal['id'] . '/edit')) ?>">تعديل</a>
    <?php endif; ?>
    <?php if (can('appointment.write')): ?>
      <a class="btn s sm" href="<?= e(url('/appointments/new?owner_id=' . (int)$animal['owner_id'] . '&patient_id=' . (int)$animal['id'])) ?>">حجز موعد</a>
    <?php endif; ?>
  </div>

  <div class="grid">
    <div><span class="muted">النوع / السلالة</span><div><?= e($speciesText) ?></div></div>
    <div><span class="muted">الجنس</span><div><?= e($sexText) ?></div></div>
    <div><span class="muted">الميلاد</span><div><?= e($birthText) ?><?php if ($ageText !== ''): ?> <span class="muted">· <?= e($ageText) ?></span><?php endif; ?></div></div>
    <div><span class="muted">Microchip</span><div class="l"><?= e($animal['microchip_no'] ?? '—') ?></div></div>
    <div><span class="muted">الشعر / اللون</span><div><?= e($coatText) ?></div></div>
    <div><span class="muted">الطبع</span><div><?= e($animal['temperament'] ?? '—') ?></div></div>
  </div>

  <?php if (!empty($animal['notes'])): ?>
    <div class="mt"><span class="muted">ملاحظات</span><div class="prewrap"><?= e($animal['notes']) ?></div></div>
  <?php endif; ?>

  <hr>

  <div class="cardhead">
    <b>سجل الزيارات</b>
    <span class="muted">آخر <?= e((string)$visitsPerAnimal) ?> زيارة</span>
  </div>
  <div class="tablewrap"><table class="stack">
    <thead><tr><th>التاريخ</th><th>الوزن</th><th>الطبيب</th><th>الحالة</th></tr></thead>
    <tbody>
    <?php if ($rows === []): ?>
      <tr><td colspan="4" class="empty">لا توجد زيارات مسجّلة لهذا الحيوان.</td></tr>
    <?php else: ?>
      <?php foreach ($rows as $v): ?>
        <tr>
          <td data-label="التاريخ"><?= e(ar_datetime((string)$v['visit_at'], $clinicTz)) ?></td>
          <td data-label="الوزن"><?= e($weight($v['weight_g'])) ?></td>
          <td data-label="الطبيب"><?= e($v['vet_name'] ?? '—') ?></td>
          <td>
            <?php if ((string)$v['status'] === 'open'): ?>
              <span class="tag w">مفتوحة</span>
            <?php else: ?>
              <span class="tag">مغلقة</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    <?php endif; ?>
    </tbody>
  </table></div>
  <?php if ($rows !== [] && $canVisit): ?>
    <p class="muted">التشخيص والملاحظات الطبية تظهر من شاشة الفحص نفسها، مش من هنا.</p>
  <?php endif; ?>
</section>
