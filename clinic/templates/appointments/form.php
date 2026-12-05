<?php
/**
 * Booking form. Two steps, because a clinic has more clients than a select can hold:
 *   ١. find the client by a few letters of the name or part of the mobile,
 *   ٢. then the appointment itself, with that client's animals in the list.
 *
 * Both steps work without JavaScript: the search is a plain GET form that reloads this page with the
 * matching clients, and each match is a link that reloads it with that client chosen. The type-ahead in
 * public/assets/app.js only saves the reload.
 *
 * Reception runs this page, so nothing here reads a symptom, a diagnosis or a treatment.
 *
 * @var array<string,mixed>|null $owner @var int $ownerId @var int $patientId
 * @var string $q @var list<array<string,mixed>> $matches @var list<array<string,mixed>> $animals
 * @var list<array<string,mixed>> $doctors @var list<int> $durations
 * @var array{h:int,m:int,ap:string} $clock @var list<int> $minutes
 * @var string $date @var string $reason
 */
$dateQs = '&date=' . rawurlencode($date);
?>
<div class="pagehead">
  <h2>موعد جديد</h2>
  <a class="btn s" href="<?= e(url('/appointments?date=' . rawurlencode($date))) ?>">رجوع للمواعيد</a>
</div>

<?php if ($owner === null): ?>
<section class="card form">
  <h3 class="sechead">١. العميل</h3>
  <form class="lookup" method="get" action="<?= e(url('/appointments/new')) ?>" role="search"
        id="client-lookup" data-url="<?= e(url('/appointments/clients')) ?>">
    <input type="hidden" name="date" value="<?= e($date) ?>">
    <label for="q">اسم العميل أو رقم الموبايل</label>
    <div class="lookuprow">
      <input class="in" id="q" name="q" type="search" value="<?= e($q) ?>" maxlength="100"
             autocomplete="off" placeholder="اكتب حرفين على الأقل — مثال: س أو 0100"
             role="combobox" aria-expanded="false" aria-controls="q-suggest" aria-autocomplete="list">
      <button class="btn s sm" type="submit">بحث</button>
    </div>
    <ul class="suggest" id="q-suggest" role="listbox" aria-label="نتائج البحث" hidden></ul>
  </form>

  <div id="client-results">
    <?php if ($q === ''): ?>
      <p class="muted">اكتب أول حروف اسم العميل أو جزء من رقم الموبايل، والنتايج هتظهر هنا.</p>
    <?php elseif ($matches === []): ?>
      <p class="muted">
        مفيش عميل بالاسم أو الرقم «<?= e($q) ?>».
        <?php if (can('owner.write')): ?><a href="<?= e(url('/clients/new')) ?>">تسجيل عميل جديد</a><?php endif; ?>
      </p>
    <?php else: ?>
      <div class="tablewrap"><table class="tbl stack">
        <thead><tr><th>العميل</th><th>الموبايل</th><th>الحيوانات</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($matches as $m): ?>
          <?php $count = (int)$m['animal_count']; ?>
          <tr>
            <td data-label="العميل">
              <?= e((string)$m['full_name']) ?>
              <?php if ((string)$m['status'] === 'inactive'): ?><span class="tag off">غير نشط</span><?php endif; ?>
            </td>
            <td class="l" data-label="الموبايل"><?= e((string)$m['phone_mobile']) ?></td>
            <td class="nowrap" data-label="الحيوانات"><?= e($count === 0 ? '—' : ar_count($count, 'حيوان واحد', 'حيوانين', 'حيوانات', 'حيوان')) ?></td>
            <td class="end">
              <a class="btn s sm" href="<?= e(url('/appointments/new?owner_id=' . (int)$m['id'] . $dateQs)) ?>">اختار</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <p class="muted">لو العميل مش في النتايج، زوّد حرفين من اسمه أو جرّب برقم الموبايل.</p>
    <?php endif; ?>
  </div>
</section>
<?php endif; ?>

<section class="card form" id="booking"<?= e($owner === null ? ' hidden' : '') ?>>
  <h3 class="sechead">٢. الموعد</h3>
  <form method="post" action="<?= e(url('/appointments')) ?>" id="booking-form"
        data-animals-url="<?= e(url('/appointments/animals')) ?>">
    <?= e(csrf_field()) ?>
    <input type="hidden" name="owner_id" id="owner-id" value="<?= e($owner === null ? '' : (string)(int)$owner['id']) ?>">

    <div class="picked" id="owner-picked"<?= e($owner === null ? ' hidden' : '') ?>>
      <div>
        <b>العميل:</b> <span id="owner-name"><?= e($owner === null ? '' : (string)$owner['full_name']) ?></span>
        · <span class="l" id="owner-phone"><?= e($owner === null ? '' : (string)$owner['phone_mobile']) ?></span>
        <?php if ($owner !== null && (string)$owner['status'] === 'inactive'): ?><span class="tag off">غير نشط</span><?php endif; ?>
      </div>
      <a class="btn s sm" href="<?= e(url('/appointments/new?date=' . rawurlencode($date))) ?>">تغيير العميل</a>
    </div>
    <p class="muted" id="owner-needed"<?= e($owner === null ? '' : ' hidden') ?>>اختار العميل الأول من فوق.</p>

    <div class="row">
      <div class="col">
        <label for="animal">الحيوان</label>
        <select id="animal" name="patient_id"<?= e($owner === null ? ' disabled' : '') ?>>
          <option value="">بدون حيوان محدد</option>
          <?php foreach ($animals as $a): ?>
            <option value="<?= e((string)(int)$a['id']) ?>"<?= e((int)$a['id'] === $patientId ? ' selected' : '') ?>><?= e((string)$a['name']) ?> · <?= e((string)$a['species']) ?></option>
          <?php endforeach; ?>
        </select>
        <p class="hint" id="animal-hint">
          <?php if ($owner === null): ?>
            قائمة الحيوانات بتتحدد بعد اختيار العميل.
          <?php elseif ($animals === []): ?>
            العميل ده مفيهوش حيوانات مسجلة.
            <?php if (can('patient.write')): ?><a href="<?= e(url('/clients/' . (int)$owner['id'] . '/animals/new')) ?>">أضف حيوان</a><?php endif; ?>
          <?php else: ?>
            الحيوانات اللي تحت العميل ده بس.
          <?php endif; ?>
        </p>
      </div>
      <div class="col">
        <label for="vet">الطبيب</label>
        <?php if ($doctors === []): ?>
          <p class="alert" role="status">مفيش طبيب مسجل في العيادة. لازم حساب بدور «طبيب بيطري» قبل حجز أي موعد — حساب مدير النظام مش بيظهر هنا.</p>
        <?php endif; ?>
        <select class="in" id="vet" name="vet_user_id" required>
          <option value="">اختار الطبيب</option>
          <?php foreach ($doctors as $d): ?>
            <option value="<?= e((string)(int)$d['id']) ?>"><?= e((string)$d['display_name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="row">
      <div class="col">
        <label for="date">التاريخ</label>
        <input class="in" id="date" type="date" name="date" required value="<?= e($date) ?>">
      </div>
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
        <p class="hint">ص = صباحًا، م = مساءً. الوقت بيتخزن ويظهر بنفس الصيغة دي في كل الشاشات.</p>
      </div>
      <div class="col">
        <label for="duration">المدة</label>
        <select class="in" id="duration" name="duration_min">
          <?php foreach ($durations as $m): ?>
            <option value="<?= e((string)$m) ?>"<?= e($m === 30 ? ' selected' : '') ?>><?= e((string)$m) ?> دقيقة</option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <label for="reason">السبب (اختياري)</label>
    <input class="in" id="reason" type="text" name="reason" maxlength="255" value="<?= e($reason) ?>">

    <p><button class="btn" type="submit">حجز</button></p>
    <p class="muted">
      الشاشة دي للاستقبال: مفيش أي بيانات طبية فيها. مش مسموح بحجزين لنفس الطبيب في نفس الوقت —
      لو الوقت محجوز، الحفظ هيرجعلك برسالة تطلب وقت تاني.
    </p>
  </form>
</section>

<?php if ($owner !== null): ?>
  <form class="nojs-only card" method="get" action="<?= e(url('/appointments/new')) ?>">
    <input type="hidden" name="owner_id" value="<?= e((string)(int)$owner['id']) ?>">
    <input type="hidden" name="date" value="<?= e($date) ?>">
    <button class="btn s sm" type="submit">تحديث القائمة</button>
    <span class="muted">يعيد تحميل الصفحة بحيوانات العميل الحالية، من غير JavaScript.</span>
  </form>
<?php endif; ?>
