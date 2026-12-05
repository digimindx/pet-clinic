<?php
/**
 * فورم الفحص: بيتفتح من موعد محجوز، فالعميل والحيوان والطبيب والوقت جايين جاهزين من الموعد.
 * النص الطبي هنا مشفّر قبل ما يتخزن، والقراءة بتطلب visit.read_clinical.
 *
 * @var array<string,mixed> $appointment @var string $when @var list<array<string,mixed>> $systems
 * @var list<int> $chosenSystems @var array<string,mixed>|null $visit @var array<string,string> $v
 * @var string $action @var string $backTo
 */
$editing = $visit !== null;
?>
<div class="pagehead">
  <h2><?= e($editing ? 'تعديل فحص' : 'فحص جديد') ?></h2>
  <a class="btn s" href="<?= e(url($backTo)) ?>">رجوع</a>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e((string)($appointment['patient_name'] ?? '')) ?></b>
    <span class="muted"><?= e((string)($appointment['owner_name'] ?? '')) ?></span>
  </div>
  <p class="muted">
    <?= e($when) ?>
    <?php if ((string)($appointment['vet_name'] ?? '') !== ''): ?> · <?= e((string)$appointment['vet_name']) ?><?php endif; ?>
    <?php if (!$editing): ?><span class="tag">من الموعد</span><?php endif; ?>
  </p>
</div>

<form method="post" action="<?= e($action) ?>" class="card">
  <?= e(csrf_field()) ?>
  <?php if (!$editing): ?>
    <input type="hidden" name="appointment_id" value="<?= e((string)(int)$appointment['id']) ?>">
  <?php endif; ?>

  <div class="row">
    <div class="col">
      <label for="weight_g">الوزن (بالجرام)</label>
      <input class="in" id="weight_g" type="number" name="weight_g" min="1" step="1" inputmode="numeric"
             value="<?= e($v['weight_g']) ?>" placeholder="مثال: 4200">
      <p class="hint">اختياري. الوزن وقت الفحص، مش وزن مسجل قبل كده.</p>
    </div>
    <div class="col">
      <label for="follow_up_on">ميعاد المتابعة</label>
      <input class="in" id="follow_up_on" type="date" name="follow_up_on" value="<?= e($v['follow_up_on']) ?>">
      <p class="hint">اختياري. لو اتحدد، الفحص بيدخل في متابعة العيادة.</p>
    </div>
  </div>

  <label for="complaint">الشكوى</label>
  <textarea class="in" id="complaint" name="complaint" rows="2" maxlength="2000"><?= e($v['complaint']) ?></textarea>

  <label for="exam">نتيجة الفحص</label>
  <textarea class="in" id="exam" name="exam" rows="4" maxlength="4000"><?= e($v['exam']) ?></textarea>

  <label for="diagnosis">التشخيص</label>
  <textarea class="in" id="diagnosis" name="diagnosis" rows="2" maxlength="2000"><?= e($v['diagnosis']) ?></textarea>

  <label for="treatment">العلاج / الروشتة</label>
  <textarea class="in" id="treatment" name="treatment" rows="4" maxlength="4000"><?= e($v['treatment']) ?></textarea>

  <label for="notes">ملاحظات</label>
  <textarea class="in" id="notes" name="notes" rows="2" maxlength="2000"><?= e($v['notes']) ?></textarea>

  <?php if ($systems !== []): ?>
    <fieldset class="systems">
      <legend>أجهزة الجسم اللي اتفحصت</legend>
      <?php foreach ($systems as $s): ?>
        <label class="check">
          <input type="checkbox" name="systems[]" value="<?= e((string)(int)$s['id']) ?>"
            <?= e(in_array((int)$s['id'], $chosenSystems, true) ? 'checked' : '') ?>>
          <?= e((string)$s['name_ar']) ?>
        </label>
      <?php endforeach; ?>
    </fieldset>
  <?php endif; ?>

  <p class="hint">الشكوى والتشخيص والعلاج بيتخزنوا مشفّرين. اللي معاه visit.read_clinical بس هو اللي يقراهم.</p>

  <div class="row">
    <button class="btn" type="submit"><?= e($editing ? 'حفظ التعديل' : 'حفظ الفحص') ?></button>
    <a class="btn s" href="<?= e(url($backTo)) ?>">إلغاء</a>
  </div>
</form>
