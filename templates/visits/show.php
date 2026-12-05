<?php
/**
 * صفحة فحص واحدة: بياناتها الأساسية للجميع (بتاريخها ووزنها وطبيبها وحالتها)،
 * والنص الطبي لصاحب visit.read_clinical بس.
 *
 * @var array<string,mixed> $visit @var array<string,string> $text @var bool $canClinical
 * @var string $when @var string $followUp @var list<array<string,mixed>> $systems
 * @var bool $canWrite @var bool $canClose
 */
$open = (string)$visit['status'] === 'open';
?>
<div class="pagehead">
  <h2>فحص <?= e((string)$visit['patient_name']) ?>
    <?php if ($open): ?><span class="tag">مفتوح</span><?php else: ?><span class="tag off">مقفول</span><?php endif; ?>
  </h2>
  <div class="row">
    <?php if ($canWrite): ?><a class="btn s" href="<?= e(url('/visits/' . (int)$visit['id'] . '/edit')) ?>">تعديل</a><?php endif; ?>
    <a class="btn s" href="<?= e(url('/clients/' . (int)$visit['owner_id'])) ?>">ملف العميل</a>
  </div>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e((string)$visit['owner_name']) ?></b>
    <span class="muted"><?= e((string)$visit['patient_name']) ?></span>
  </div>
  <p class="muted">
    <?= e($when) ?>
    <?php if ((string)($visit['vet_name'] ?? '') !== ''): ?> · <?= e((string)$visit['vet_name']) ?><?php endif; ?>
    <?php if ($visit['weight_g'] !== null): ?> · <?= e(number_format((int)$visit['weight_g'] / 1000, 2, '.', '') . ' كجم') ?><?php endif; ?>
  </p>
  <?php if ($systems !== []): ?>
    <p class="tags">
      <?php foreach ($systems as $s): ?><span class="tag"><?= e((string)$s['name_ar']) ?></span><?php endforeach; ?>
    </p>
  <?php endif; ?>
  <?php if ($followUp !== ''): ?>
    <p>ميعاد المتابعة: <b><?= e($followUp) ?></b></p>
  <?php endif; ?>
</div>

<?php if (!$canClinical): ?>
  <div class="alert" role="status">النص الطبي محتاج صلاحية <b>visit.read_clinical</b>. اللي ظاهر فوق هو بيانات الفحص الأساسية بس.</div>
<?php else: ?>
  <?php foreach ([
      'complaint' => 'الشكوى',
      'exam' => 'نتيجة الفحص',
      'diagnosis' => 'التشخيص',
      'treatment' => 'العلاج / الروشتة',
      'notes' => 'ملاحظات',
  ] as $key => $label): ?>
    <?php if (trim((string)($text[$key] ?? '')) !== ''): ?>
      <div class="card">
        <div class="cardhead"><b><?= e($label) ?></b></div>
        <p class="prose"><?= e((string)$text[$key]) ?></p>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($canClose): ?>
  <form method="post" action="<?= e(url('/visits/' . (int)$visit['id'] . '/close')) ?>" class="card">
    <?= e(csrf_field()) ?>
    <p class="hint">إغلاق الفحص معناه إنه خلص. مش بيتمسح، ومش بيتعدل بعد كده.</p>
    <button class="btn" type="submit">إغلاق الفحص</button>
  </form>
<?php endif; ?>
