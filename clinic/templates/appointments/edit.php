<?php
/**
 * تعديل موعد: الطبيب المسؤول، الوقت، المدة، والسبب. الشاشة دي هي اللي بتحوّل موعد قديم متسجل باسم
 * مدير النظام إلى طبيب حقيقي. مفيش أي بيانات طبية هنا.
 *
 * @var array<string,mixed> $appointment @var string $date @var array{h:int,m:int,ap:string} $clock
 * @var list<int> $minutes @var list<int> $durations @var list<array<string,mixed>> $doctors
 * @var int $vetId @var bool $legacyVet @var string $reason @var int $duration @var string $action
 */
?>
<div class="pagehead">
  <h2>تعديل موعد</h2>
  <a class="btn s" href="<?= e(url('/appointments?date=' . $date)) ?>">رجوع</a>
</div>

<div class="card">
  <div class="cardhead">
    <b><?= e((string)($appointment['patient_name'] ?? 'بدون حيوان محدد')) ?></b>
    <span class="muted"><?= e((string)($appointment['owner_name'] ?? '')) ?></span>
  </div>
  <p class="muted">
    <?= e(ar_date(new DateTimeImmutable($date))) ?>
    <?php if ($legacyVet): ?>
      · <span class="tag off">مسجل باسم <?= e((string)($appointment['vet_name'] ?? 'حساب مش طبيب')) ?></span>
    <?php endif; ?>
  </p>
</div>

<form method="post" action="<?= e($action) ?>" class="card">
  <?= e(csrf_field()) ?>

  <?php if ($legacyVet): ?>
    <p class="alert" role="status">
      الموعد ده متسجل باسم <?= e((string)($appointment['vet_name'] ?? 'حساب مش طبيب')) ?>، ومش بيظهر في قوائم أي طبيب.
      اختار الطبيب الحقيقي المسؤول عن الموعد من القائمة تحت.
    </p>
  <?php endif; ?>

  <div class="row">
    <div class="col">
      <label for="vet">الطبيب</label>
      <?php if ($doctors === []): ?>
        <p class="alert" role="status">مفيش طبيب مسجل في العيادة. لازم حساب بدور «طبيب بيطري» — حساب مدير النظام مش بيظهر هنا.</p>
      <?php endif; ?>
      <select class="in" id="vet" name="vet_user_id" required>
        <option value="">اختار الطبيب</option>
        <?php foreach ($doctors as $d): ?>
          <option value="<?= e((string)(int)$d['id']) ?>"<?= e((int)$d['id'] === $vetId ? ' selected' : '') ?>><?= e((string)$d['display_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col">
      <label for="date">التاريخ</label>
      <input class="in" id="date" type="date" name="date" required value="<?= e($date) ?>">
    </div>
  </div>

  <div class="row">
    <div class="col">
      <label for="time_h">الوقت</label>
      <div class="clockrow" dir="ltr">
        <select id="time_h" name="time_h" aria-label="الساعة">
          <?php for ($h = 1; $h <= 12; $h++): ?>
            <option value="<?= e((string)$h) ?>"<?= e($h === (int)$clock['h'] ? ' selected' : '') ?>><?= e((string)$h) ?></option>
          <?php endfor; ?>
        </select>
        <span class="clocksep">:</span>
        <select id="time_m" name="time_m" aria-label="الدقيقة">
          <?php foreach ($minutes as $m): ?>
            <option value="<?= e((string)$m) ?>"<?= e((int)$m === (int)$clock['m'] ? ' selected' : '') ?>><?= e(str_pad((string)$m, 2, '0', STR_PAD_LEFT)) ?></option>
          <?php endforeach; ?>
        </select>
        <select id="time_ap" name="time_ap" aria-label="ص أو م">
          <option value="am"<?= e($clock['ap'] === 'am' ? ' selected' : '') ?>>ص</option>
          <option value="pm"<?= e($clock['ap'] === 'pm' ? ' selected' : '') ?>>م</option>
        </select>
      </div>
      <p class="hint">ص = صباحًا، م = مساءً.</p>
    </div>
    <div class="col">
      <label for="duration">المدة</label>
      <select class="in" id="duration" name="duration_min">
        <?php foreach ($durations as $m): ?>
          <option value="<?= e((string)$m) ?>"<?= e($m === $duration ? ' selected' : '') ?>><?= e((string)$m) ?> دقيقة</option>
        <?php endforeach; ?>
      </select>
    </div>
  </div>

  <label for="reason">السبب (اختياري)</label>
  <input class="in" id="reason" type="text" name="reason" maxlength="255" value="<?= e($reason) ?>">

  <p><button class="btn" type="submit">حفظ التعديل</button></p>
  <p class="muted">مش مسموح بحجزين لنفس الطبيب في نفس الوقت — لو الوقت محجوز، الحفظ هيرجعلك برسالة.</p>
</form>
