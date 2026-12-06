<?php
/**
 * صفحة فحص واحد: البيانات الأساسية والحالة للجميع، والنص الطبي والوصفة والمرفقات
 * لصاحب الفحص أو للأدمن بس (visit.read_clinical + ملكية الفحص).
 *
 * @var array<string,mixed> $visit @var array<string,string> $text @var list<array{label:string,value:string}> $vitals
 * @var array<string,string> $extras @var list<array<string,mixed>> $speciesFields @var list<array<string,mixed>> $meds
 * @var list<array<string,mixed>> $attachments @var list<array<string,mixed>> $addenda
 * @var list<array<string,mixed>> $vaccines @var bool $canClinical @var string $when @var string $followUp @var string $tz
 * @var list<array<string,mixed>> $systems @var bool $canWrite @var bool $canClose @var bool $canAddendum
 * @var bool $canPrint
 */
$open = (string)$visit['status'] === 'open';
$injected = false;
foreach ($meds as $m) {
    if ((int)($m['injected_in_clinic'] ?? 0) === 1) {
        $injected = true;
    }
}
$speciesLabels = [];
foreach ($speciesFields as $f) {
    $speciesLabels[(string)$f['code']] = (string)$f['label_ar'];
}
?>
<div class="pagehead">
  <h2>فحص <?= e((string)$visit['patient_name']) ?>
    <?php if ($open): ?><span class="tag">مفتوح</span><?php else: ?><span class="tag off">مقفول</span><?php endif; ?>
  </h2>
  <div class="row">
    <?php if ($canWrite): ?><a class="btn s" href="<?= e(url('/visits/' . (int)$visit['id'] . '/wizard/1')) ?>">كمّل الفحص</a><?php endif; ?>
    <?php if ($canPrint): ?><a class="btn s" href="<?= e(url('/visits/' . (int)$visit['id'] . '/prescription')) ?>" target="_blank" rel="noopener">طباعة الروشتة (A5)</a><?php endif; ?>
    <a class="btn s" href="<?= e(url('/clients/' . (int)$visit['owner_id'])) ?>">ملف العميل</a>
  </div>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e((string)$visit['owner_name']) ?></b>
    <span class="muted"><?= e((string)$visit['patient_name']) ?><?php if ((string)($visit['species_name'] ?? '') !== ''): ?> · <?= e((string)$visit['species_name']) ?><?php endif; ?></span>
  </div>
  <p class="muted">
    <?= e($when) ?>
    <?php if ((string)($visit['vet_name'] ?? '') !== ''): ?> · <?= e((string)$visit['vet_name']) ?><?php endif; ?>
    <?php if ($visit['weight_g'] !== null): ?> · <?= e(number_format((int)$visit['weight_g'] / 1000, 2, '.', '') . ' كجم') ?><?php endif; ?>
  </p>
  <?php if ($vitals !== []): ?>
    <ul class="vitalsview">
      <?php foreach ($vitals as $row): ?>
        <li><span class="k"><?= e($row['label']) ?></span><b><?= e($row['value']) ?></b></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php if ($systems !== []): ?>
    <div class="sysrow">
      <span class="muted">أجهزة اتم فحصها</span>
      <span class="tags">
        <?php foreach ($systems as $s): ?><span class="tag"><?= e((string)$s['name_ar']) ?></span><?php endforeach; ?>
      </span>
    </div>
  <?php endif; ?>
  <?php if ($followUp !== ''): ?>
    <p>ميعاد المتابعة: <b><?= e($followUp) ?></b>
      <?php if ((int)($visit['follow_up_appointment_id'] ?? 0) > 0): ?><span class="muted">· محجوز في التقويم</span><?php endif; ?>
    </p>
  <?php endif; ?>
</div>

<?php if (!$canClinical): ?>
  <div class="alert" role="status">النص الطبي محتاج صلاحية <b>visit.read_clinical</b> على فحص من فحوصاتك. اللي ظاهر فوق هو بيانات الفحص الأساسية بس.</div>
<?php else: ?>
  <?php foreach ([
      'complaint' => 'الشكوى',
      'exam' => 'نتيجة الفحص',
      'diagnosis' => 'التشخيص',
      'treatment' => 'خطة العلاج',
      'notes' => 'ملاحظات',
  ] as $key => $label): ?>
    <?php if (trim((string)($text[$key] ?? '')) !== ''): ?>
      <div class="card">
        <div class="cardhead"><b><?= e($label) ?></b></div>
        <p class="prose"><?= e((string)$text[$key]) ?></p>
      </div>
    <?php endif; ?>
  <?php endforeach; ?>

  <?php if ($extras !== []): ?>
    <div class="card">
      <div class="cardhead"><b>حقول خاصة بالنوع</b></div>
      <ul class="vitalsview">
        <?php foreach ($extras as $code => $value): ?>
          <li><span class="k"><?= e($speciesLabels[$code] ?? $code) ?></span><b><?= e($value) ?></b></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <div class="card">
    <div class="cardhead"><b>الوصفة</b>
      <?php if ($meds !== []): ?><span class="muted"><?= e((string)count($meds)) ?> دواء</span><?php endif; ?>
    </div>
    <?php if ($meds === []): ?>
      <p class="muted">مفيش أدوية متسجلة في الفحص ده.</p>
    <?php else: ?>
      <table class="table">
        <thead>
          <tr>
            <th>اسم الدواء</th><th>الجرعة</th><th>الطريقة</th><th>التكرار</th><th>المدة</th><th>الكمية</th>
            <?php if ($injected): ?><th>وصف</th><?php endif; ?>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($meds as $m): ?>
            <tr>
              <td data-label="الدواء"><?= e((string)$m['drug_name']) ?></td>
              <td data-label="الجرعة"><?= e((string)($m['dose'] ?? '')) ?></td>
              <td data-label="الطريقة"><?= e((string)($m['route'] ?? '')) ?></td>
              <td data-label="التكرار"><?= e((string)($m['frequency'] ?? '')) ?></td>
              <td data-label="المدة"><?= e((string)($m['duration'] ?? '')) ?></td>
              <td data-label="الكمية"><?= e((string)($m['qty'] ?? '')) ?></td>
              <?php if ($injected): ?>
                <td data-label="وصف"><?= e((int)($m['injected_in_clinic'] ?? 0) === 1 ? 'تم الحقن في العيادة' : '') ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <?php if ($vaccines !== []): ?>
    <div class="card">
      <div class="cardhead"><b>تحصينات اتسجلت في الفحص</b></div>
      <ul class="attachlist">
        <?php foreach ($vaccines as $vc): ?>
          <li>
            <b><?= e((string)$vc['vaccine_name']) ?></b>
            <span class="muted">اتعمل <?= e(ar_date_str((string)$vc['given_on'])) ?><?php if ((string)($vc['next_due_on'] ?? '') !== ''): ?> · الاستحقاق القادم <?= e(ar_date_str((string)$vc['next_due_on'])) ?><?php endif; ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <div class="card" id="attachments">
    <div class="cardhead"><b>المرفقات</b><span class="muted">JPG / PNG / PDF · 10 ميجا</span></div>
    <?php if ($attachments === []): ?>
      <p class="muted">مفيش مرفقات.</p>
    <?php else: ?>
      <ul class="attachlist">
        <?php foreach ($attachments as $a): ?>
          <li>
            <a href="<?= e(url('/visits/' . (int)$visit['id'] . '/attachments/' . (int)$a['id'])) ?>" target="_blank" rel="noopener"><?= e((string)$a['filename']) ?></a>
            <?php $kb = (int)$a['byte_size'] < 1024 ? 'أقل من 1 ك.ب' : round(((int)$a['byte_size']) / 1024) . ' ك.ب'; ?>
            <span class="muted"><?= e($kb) ?><?php if ((string)($a['note'] ?? '') !== ''): ?> · <?= e((string)$a['note']) ?><?php endif; ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <?php if ($canWrite): ?>
      <p class="hint">المرفقات بتتضاف من خطوة المرفقات في الفحص.</p>
      <a class="btn s" href="<?= e(url('/visits/' . (int)$visit['id'] . '/wizard/6')) ?>">إضافة مرفق</a>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($addenda !== [] && $canClinical): ?>
  <div class="card">
    <div class="cardhead"><b>إضافات بعد الإغلاق</b></div>
    <?php foreach ($addenda as $a): ?>
      <div class="addendum">
        <div class="muted"><?= e((string)($a['by_name'] ?? '')) ?> · <?= e(dt_local((string)$a['created_at'], $tz, 'Y-m-d')) ?></div>
        <p class="prose"><?= e((string)$a['note']) ?></p>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($canAddendum && $canClinical): ?>
  <form method="post" action="<?= e(url('/visits/' . (int)$visit['id'] . '/addenda')) ?>" class="card">
    <?= e(csrf_field()) ?>
    <label for="note">إضافة على الفحص</label>
    <textarea class="in" id="note" name="note" rows="3" maxlength="4000" required></textarea>
    <p class="hint">الفحص مقفول ومش بيتعدل. الإضافة بتتسجل باسمك وبتاريخها، والنص الأصلي بيفضل زي ما هو.</p>
    <button class="btn" type="submit">تسجيل الإضافة</button>
  </form>
<?php endif; ?>

<?php if ($canClose): ?>
  <form method="post" action="<?= e(url('/visits/' . (int)$visit['id'] . '/close')) ?>" class="card">
    <?= e(csrf_field()) ?>
    <p class="hint">إغلاق الفحص معناه إنه خلص. مش بيتمسح، ومش بيتعدل بعد كده.</p>
    <button class="btn" type="submit">إغلاق الفحص</button>
  </form>
<?php endif; ?>
