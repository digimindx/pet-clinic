<?php
/**
 * شاشة خطوة واحدة من خطوات الفحص. كل خطوة موضوع واحد، والمسودة محفوظة في الداتابيز من أول خطوة،
 * وكل «التالي» بيحفظ الخطوة. app.js بيعمل حفظ تلقائي لنفس الخطوة، فالتحديث أو الرجوع مش بيضيع شغل.
 *
 * @var int $step @var array<int,string> $steps @var int $stepCount @var string $stepLabel
 * @var int|null $prevStep @var bool $isLast @var array<string,mixed> $visit @var array<string,mixed> $patient
 * @var string $when @var array<string,string> $v @var list<array<string,mixed>> $systems
 * @var list<int> $chosenSystems @var list<array<string,mixed>> $speciesFields @var array<string,string> $extras
 * @var list<array<string,string>> $meds @var list<array<string,mixed>> $vaccines
 * @var list<array<string,mixed>> $attachments @var string $followUp @var string $action
 * @var string $autosaveUrl @var string $showUrl
 */
use Clinic\Controllers\VisitsController;

$stepUrl = static fn (int $n): string => url('/visits/' . (int)$visit['id'] . '/wizard/' . $n);
$today = date('Y-m-d');
?>
<div class="pagehead">
  <h2>فحص <?= e((string)$visit['patient_name']) ?></h2>
  <div class="row">
    <a class="btn s" href="<?= e(url($showUrl)) ?>">صفحة الفحص</a>
  </div>
</div>

<div class="card wizhead">
  <div class="cardhead">
    <b><?= e((string)$visit['patient_name']) ?></b>
    <span class="muted"><?= e((string)($patient['owner_name'] ?? '')) ?> · <?= e($when) ?></span>
  </div>
  <div class="wizbar">
    <div class="wizcount">
      خطوة <b><?= e((string)$step) ?></b> من <?= e((string)$stepCount) ?> · <?= e($stepLabel) ?>
      <span class="muted">(فاضل <?= e((string)max(0, $stepCount - $step)) ?>)</span>
    </div>
    <div class="wiztrack s<?= e((string)$step) ?>" role="progressbar" aria-valuemin="1"
         aria-valuemax="<?= e((string)$stepCount) ?>" aria-valuenow="<?= e((string)$step) ?>"
         aria-label="تقدم الفحص"><span></span></div>
    <ol class="wizsteps">
      <?php foreach ($steps as $n => $label): ?>
        <li class="wizstep<?= e($n === $step ? ' on' : ($n < $step ? ' done' : '')) ?>">
          <?php if ($n < $step): ?>
            <a href="<?= e($stepUrl((int)$n)) ?>"><span class="wiznum"><?= e((string)$n) ?></span><span class="wizlabel"><?= e($label) ?></span></a>
          <?php else: ?>
            <span class="wiznum"><?= e((string)$n) ?></span><span class="wizlabel"><?= e($label) ?></span>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ol>
  </div>
</div>

<?php if ($step === 6): ?>
  <div class="card" id="attachments">
    <div class="cardhead"><b>مرفقات الفحص</b><span class="muted">JPG / PNG / PDF · 10 ميجا كحد أقصى</span></div>
    <?php if ($attachments === []): ?>
      <p class="muted">مفيش مرفقات لسه.</p>
    <?php else: ?>
      <ul class="attachlist">
        <?php foreach ($attachments as $a): ?>
          <li>
            <a href="<?= e(url('/visits/' . (int)$visit['id'] . '/attachments/' . (int)$a['id'])) ?>" target="_blank" rel="noopener">
              <?= e((string)$a['filename']) ?>
            </a>
            <span class="muted"><?= e((string)round(((int)$a['byte_size']) / 1024)) ?> ك.ب<?php if ((string)($a['note'] ?? '') !== ''): ?> · <?= e((string)$a['note']) ?><?php endif; ?></span>
            <form method="post" action="<?= e(url('/visits/' . (int)$visit['id'] . '/attachments/' . (int)$a['id'] . '/delete')) ?>" class="inlineform">
              <?= e(csrf_field()) ?>
              <button class="btn s danger" type="submit">حذف</button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/visits/' . (int)$visit['id'] . '/attachments')) ?>" enctype="multipart/form-data" class="attachform">
      <?= e(csrf_field()) ?>
      <input type="hidden" name="return" value="wizard">
      <div class="row">
        <div class="col">
          <label for="file">الملف</label>
          <input class="in" id="file" type="file" name="file" accept="image/jpeg,image/png,application/pdf" required>
        </div>
        <div class="col">
          <label for="kind">النوع</label>
          <select class="in" id="kind" name="kind">
            <option value="xray">أشعة</option>
            <option value="photo">صورة</option>
            <option value="doc">مستند</option>
          </select>
        </div>
        <div class="col">
          <label for="note">وصف قصير</label>
          <input class="in" id="note" name="note" maxlength="255" placeholder="اختياري">
        </div>
      </div>
      <button class="btn s" type="submit">رفع المرفق</button>
    </form>
  </div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" class="card wizcard" data-autosave="<?= e($autosaveUrl) ?>">
  <?= e(csrf_field()) ?>

  <?php if ($step === 1): ?>
    <p class="hint">كلها اختيارية، واللي مش هتقيسه سيبه فاضي.</p>
    <div class="vitals">
      <div class="col">
        <label for="weight_g">الوزن (جرام)</label>
        <input class="in" id="weight_g" type="number" name="weight_g" min="1" step="1" inputmode="numeric" value="<?= e($v['weight_g']) ?>" placeholder="4200">
      </div>
      <div class="col">
        <label for="temp_c">الحرارة °C</label>
        <input class="in" id="temp_c" type="text" name="temp_c" inputmode="decimal" value="<?= e($v['temp_c']) ?>" placeholder="38.5">
      </div>
      <div class="col">
        <label for="heart_rate">النبض /د</label>
        <input class="in" id="heart_rate" type="number" name="heart_rate" min="1" max="400" inputmode="numeric" value="<?= e($v['heart_rate']) ?>">
      </div>
      <div class="col">
        <label for="resp_rate">التنفس /د</label>
        <input class="in" id="resp_rate" type="number" name="resp_rate" min="1" max="400" inputmode="numeric" value="<?= e($v['resp_rate']) ?>">
      </div>
      <div class="col">
        <label for="mucous">الأغشية المخاطية</label>
        <select class="in" id="mucous" name="mucous">
          <option value="">—</option>
          <?php foreach (VisitsController::MUCOUS as $opt): ?>
            <option value="<?= e($opt) ?>"<?= e($v['mucous'] === $opt ? ' selected' : '') ?>><?= e($opt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col">
        <label for="crt">CRT</label>
        <select class="in" id="crt" name="crt">
          <option value="">—</option>
          <?php foreach (VisitsController::CRT as $opt): ?>
            <option value="<?= e($opt) ?>"<?= e($v['crt'] === $opt ? ' selected' : '') ?>><?= e($opt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col">
        <label for="hydration">الترطيب</label>
        <select class="in" id="hydration" name="hydration">
          <option value="">—</option>
          <?php foreach (VisitsController::HYDRATION as $opt): ?>
            <option value="<?= e($opt) ?>"<?= e($v['hydration'] === $opt ? ' selected' : '') ?>><?= e($opt) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col">
        <label for="bcs">BCS (1–9)</label>
        <select class="in" id="bcs" name="bcs">
          <option value="">—</option>
          <?php for ($i = 1; $i <= 9; $i++): ?>
            <option value="<?= e($i) ?>"<?= e($v['bcs'] === (string)$i ? ' selected' : '') ?>><?= e($i) ?></option>
          <?php endfor; ?>
        </select>
      </div>
      <div class="col">
        <label for="pain">درجة الألم (0–10)</label>
        <select class="in" id="pain" name="pain">
          <option value="">—</option>
          <?php for ($i = 0; $i <= 10; $i++): ?>
            <option value="<?= e($i) ?>"<?= e($v['pain'] === (string)$i ? ' selected' : '') ?>><?= e($i) ?></option>
          <?php endfor; ?>
        </select>
      </div>
    </div>

  <?php elseif ($step === 2): ?>
    <label for="complaint">الشكوى <span class="req">(مطلوبة)</span></label>
    <textarea class="in" id="complaint" name="complaint" rows="3" maxlength="2000" required><?= e($v['complaint']) ?></textarea>

    <label for="exam">نتيجة الفحص</label>
    <textarea class="in" id="exam" name="exam" rows="5" maxlength="4000"><?= e($v['exam']) ?></textarea>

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

    <?php if ($speciesFields !== []): ?>
      <fieldset class="systems">
        <legend>حقول خاصة بالنوع (<?= e((string)($patient['species_name'] ?? '')) ?>)</legend>
        <?php foreach ($speciesFields as $f): ?>
          <?php $code = (string)$f['code']; $val = (string)($extras[$code] ?? ''); ?>
          <div class="col">
            <label for="extra_<?= e($code) ?>"><?= e((string)$f['label_ar']) ?></label>
            <?php if ((string)$f['kind'] === 'select'): ?>
              <select class="in" id="extra_<?= e($code) ?>" name="extras[<?= e($code) ?>]">
                <option value="">—</option>
                <?php foreach (array_map('trim', explode(',', (string)($f['options'] ?? ''))) as $opt): ?>
                  <?php if ($opt !== ''): ?>
                    <option value="<?= e($opt) ?>"<?= e($val === $opt ? ' selected' : '') ?>><?= e($opt) ?></option>
                  <?php endif; ?>
                <?php endforeach; ?>
              </select>
            <?php else: ?>
              <input class="in" id="extra_<?= e($code) ?>" name="extras[<?= e($code) ?>]" value="<?= e($val) ?>"
                     <?= e((string)$f['kind'] === 'number' ? 'inputmode="decimal"' : '') ?> maxlength="255">
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </fieldset>
    <?php endif; ?>

  <?php elseif ($step === 3): ?>
    <label for="diagnosis">التشخيص <span class="req">(مطلوب)</span></label>
    <textarea class="in" id="diagnosis" name="diagnosis" rows="3" maxlength="2000" required><?= e($v['diagnosis']) ?></textarea>

    <label for="treatment">خطة العلاج</label>
    <textarea class="in" id="treatment" name="treatment" rows="5" maxlength="4000"><?= e($v['treatment']) ?></textarea>

    <label for="notes">ملاحظات</label>
    <textarea class="in" id="notes" name="notes" rows="2" maxlength="2000"><?= e($v['notes']) ?></textarea>

  <?php elseif ($step === 4): ?>
    <p class="hint">صف لكل دواء. أي دواء اتحقن في العيادة (مش تحصين) علّم عليه، وبيطلع في الروشتة بعمود «وصف».</p>
    <div class="meds" data-meds>
      <?php foreach (array_values($meds) as $i => $m): ?>
        <div class="medrow">
          <div class="col">
            <label>اسم الدواء</label>
            <input class="in" name="meds[<?= e($i) ?>][name]" value="<?= e((string)$m['name']) ?>" maxlength="255" placeholder="أموكسيسيلين">
          </div>
          <div class="col">
            <label>الجرعة</label>
            <input class="in" name="meds[<?= e($i) ?>][dose]" value="<?= e((string)$m['dose']) ?>" maxlength="100" placeholder="0.5 مل">
          </div>
          <div class="col">
            <label>الطريقة</label>
            <select class="in" name="meds[<?= e($i) ?>][route]">
              <option value="">—</option>
              <?php foreach (VisitsController::ROUTES as $opt): ?>
                <option value="<?= e($opt) ?>"<?= e((string)$m['route'] === $opt ? ' selected' : '') ?>><?= e($opt) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col">
            <label>التكرار</label>
            <input class="in" name="meds[<?= e($i) ?>][freq]" value="<?= e((string)$m['freq']) ?>" maxlength="100" placeholder="كل 12 ساعة">
          </div>
          <div class="col">
            <label>المدة (أيام)</label>
            <input class="in" name="meds[<?= e($i) ?>][days]" value="<?= e((string)$m['days']) ?>" inputmode="numeric" maxlength="3">
          </div>
          <div class="col">
            <label>الكمية</label>
            <input class="in" name="meds[<?= e($i) ?>][qty]" value="<?= e((string)$m['qty']) ?>" inputmode="numeric" maxlength="3">
          </div>
          <div class="col medinj">
            <label class="check">
              <input type="checkbox" name="meds[<?= e($i) ?>][injected]" value="1"<?= e((string)$m['injected'] === '1' ? ' checked' : '') ?>>
              تم الحقن في العيادة
            </label>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <button class="btn s" type="button" data-med-add>صف دواء تاني</button>

  <?php elseif ($step === 5): ?>
    <p class="hint">لو اتعمل تحصين في الفحص ده، سجله هنا: بيتحفظ في سجل التحصينات وبيظهر في متابعة التطعيمات.</p>
    <?php if ($vaccines !== []): ?>
      <ul class="attachlist">
        <?php foreach ($vaccines as $vc): ?>
          <li>
            <b><?= e((string)$vc['vaccine_name']) ?></b>
            <span class="muted">اتعمل <?= e((string)$vc['given_on']) ?><?php if ((string)($vc['next_due_on'] ?? '') !== ''): ?> · الاستحقاق القادم <?= e((string)$vc['next_due_on']) ?><?php endif; ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <div class="row">
      <div class="col">
        <label for="vaccine_name">اسم التحصين</label>
        <input class="in" id="vaccine_name" name="vaccine_name" maxlength="150" placeholder="مثال: سعار">
      </div>
      <div class="col">
        <label for="vaccine_given_on">تاريخ التحصين</label>
        <input class="in" id="vaccine_given_on" type="date" name="vaccine_given_on" value="<?= e($today) ?>">
      </div>
      <div class="col">
        <label for="vaccine_next_due_on">الاستحقاق القادم</label>
        <input class="in" id="vaccine_next_due_on" type="date" name="vaccine_next_due_on">
      </div>
    </div>

  <?php elseif ($step === 7): ?>
    <label for="follow_up_on">تاريخ المتابعة</label>
    <input class="in" id="follow_up_on" type="date" name="follow_up_on" value="<?= e($v['follow_up_on']) ?>">
    <p class="hint" data-followup-ar hidden></p>
    <p class="hint">
      لو حددت تاريخ، بيتعمل موعد حقيقي في التقويم لنفس الحيوان والعميل بنفس توقيت الزيارة،
      وبيظهر في شاشة المواعيد وعدّادات اليوم زي أي حجز.
      <?php if ($followUp !== ''): ?>المتابعة المسجلة حاليًا: <b><?= e($followUp) ?></b>.<?php endif; ?>
    </p>
    <p class="hint">«إنهاء الفحص» بيقفل الفحص: مش بيتعدل بعد كده، والإضافة بتتكتب كـ addendum مؤرخ باسمك.</p>
  <?php endif; ?>

  <div class="wizfoot">
    <?php if ($prevStep !== null): ?>
      <a class="btn s" href="<?= e($stepUrl((int)$prevStep)) ?>">السابق</a>
    <?php endif; ?>
    <button class="btn" type="submit"><?= e($isLast ? 'إنهاء الفحص' : 'التالي') ?></button>
    <span class="autosave" data-autosave-status aria-live="polite">المسودة بتتحفظ تلقائيًا</span>
  </div>
</form>
