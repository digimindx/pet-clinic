<?php
/**
 * Animal form, used for both "new" and "edit".
 * @var array<string,mixed> $client @var ?array<string,mixed> $animal
 * @var list<array<string,mixed>> $species @var list<array<string,mixed>> $breeds
 * @var list<array<string,mixed>> $coats @var list<array<string,mixed>> $registries
 * @var array<string,string> $errors @var array<string,mixed> $old
 * @var string $action @var string $today
 */
$value = static function (string $k) use ($animal, $old): string {
    if (array_key_exists($k, $old)) {
        return (string)$old[$k];
    }
    return $animal !== null ? (string)($animal[$k] ?? '') : '';
};
$checked = static function (string $k) use ($animal, $old): bool {
    if (array_key_exists($k, $old)) {
        return (string)$old[$k] === '1';
    }
    return $animal !== null && (int)($animal[$k] ?? 0) === 1;
};
$sel = static fn(int $id): string => $value('species_id') === (string)$id ? 'selected' : '';
$selBreed = static fn(int $id): string => $value('breed_id') === (string)$id ? 'selected' : '';
$selCoat = static fn(int $id): string => $value('coat_type_id') === (string)$id ? 'selected' : '';
$selReg = static fn(int $id): string => $value('microchip_registry_id') === (string)$id ? 'selected' : '';
$bySpecies = [];
foreach ($breeds as $b) {
    $bySpecies[(int)$b['species_id']][] = $b;
}
// The breed list is scoped to the chosen species: a nurse picking "بلدي" under كلب was a real mistake.
$currentSpecies = (int)$value('species_id');
$breedPool = $currentSpecies > 0 ? ($bySpecies[$currentSpecies] ?? []) : [];
$breedJson = [];
foreach ($breeds as $b) {
    $breedJson[] = ['id' => (int)$b['id'], 'species_id' => (int)$b['species_id'], 'name_ar' => (string)$b['name_ar']];
}
$heading = $animal === null ? 'حيوان جديد' : 'تعديل الحيوان';
?>
<div class="pagehead">
  <h2><?= e($heading) ?></h2>
  <a class="btn s" href="<?= e(url('/clients/' . (int)$client['id'])) ?>">رجوع للعميل</a>
</div>
<p class="muted">العميل: <a href="<?= e(url('/clients/' . (int)$client['id'])) ?>"><?= e($client['full_name']) ?></a></p>

<form class="card form" method="post" action="<?= e($action) ?>">
  <?= e(csrf_field()) ?>

  <div class="grid">
    <div>
      <label for="name">اسم الحيوان <span class="req">*</span></label>
      <input id="name" name="name" class="in" type="text" maxlength="100" required
             value="<?= e($value('name')) ?>" <?= e($animal === null ? 'autofocus' : '') ?>>
      <?php if (isset($errors['name'])): ?><div class="field-err"><?= e($errors['name']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="species_id">النوع <span class="req">*</span></label>
      <select id="species_id" name="species_id" class="in" required>
        <option value="">— اختر —</option>
        <?php foreach ($species as $s): ?>
          <option value="<?= e((string)(int)$s['id']) ?>" <?= e($sel((int)$s['id'])) ?>><?= e($s['name_ar']) ?><?php if ($s['name_en'] !== ''): ?> (<?= e($s['name_en']) ?>)<?php endif; ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (isset($errors['species_id'])): ?><div class="field-err"><?= e($errors['species_id']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="grid">
    <div>
      <label for="breed_id">السلالة</label>
      <select id="breed_id" name="breed_id" class="in" data-breeds="<?= e(json_encode($breedJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
        <option value="">— غير محددة —</option>
        <?php if ($currentSpecies > 0): ?>
          <?php foreach ($breedPool as $b): ?>
            <option value="<?= e((string)(int)$b['id']) ?>" <?= e($selBreed((int)$b['id'])) ?>><?= e($b['name_ar']) ?></option>
          <?php endforeach; ?>
        <?php else: ?>
          <?php foreach ($species as $s): ?>
            <?php $group = $bySpecies[(int)$s['id']] ?? []; ?>
            <?php if ($group === []) { continue; } ?>
            <optgroup label="<?= e($s['name_ar']) ?>">
              <?php foreach ($group as $b): ?>
                <option value="<?= e((string)(int)$b['id']) ?>" <?= e($selBreed((int)$b['id'])) ?>><?= e($b['name_ar']) ?></option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        <?php endif; ?>
      </select>
      <div class="hint" id="breed-hint"><?php if ($currentSpecies > 0 && $breedPool === []): ?>مفيش سلالات مسجّلة للنوع ده — اكتبها في الخانة اللي جنبه.<?php elseif ($currentSpecies > 0): ?>القائمة مقصورة على سلالات النوع المختار.<?php else: ?>اختار النوع الأول، وقائمة السلالة هتتقلّم عليه.<?php endif; ?></div>
      <?php if (isset($errors['breed_id'])): ?><div class="field-err"><?= e($errors['breed_id']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="breed_text">أو اكتب السلالة</label>
      <input id="breed_text" name="breed_text" class="in" type="text" maxlength="100"
             placeholder="مثلاً: بلدي، أو مختلط" value="<?= e($value('breed_text')) ?>">
      <div class="hint">لو كتبت سلالة هنا، الاختيار من القائمة يتلغى.</div>
      <?php if (isset($errors['breed_text'])): ?><div class="field-err"><?= e($errors['breed_text']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="grid">
    <div>
      <label for="sex">الجنس <span class="req">*</span></label>
      <select id="sex" name="sex" class="in" required>
        <?php $sexNow = $value('sex') !== '' ? $value('sex') : 'unknown'; ?>
        <?php foreach (['unknown' => 'غير محدد', 'male' => 'ذكر', 'female' => 'أنثى'] as $code => $label): ?>
          <option value="<?= e($code) ?>" <?= e($sexNow === $code ? 'selected' : '') ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (isset($errors['sex'])): ?><div class="field-err"><?= e($errors['sex']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="color">اللون</label>
      <input id="color" name="color" class="in" type="text" maxlength="60" value="<?= e($value('color')) ?>">
      <?php if (isset($errors['color'])): ?><div class="field-err"><?= e($errors['color']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="coat_type_id">نوع الشعر</label>
      <select id="coat_type_id" name="coat_type_id" class="in">
        <option value="">— غير محدد —</option>
        <?php foreach ($coats as $c): ?>
          <option value="<?= e((string)(int)$c['id']) ?>" <?= e($selCoat((int)$c['id'])) ?>><?= e($c['name_ar']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (isset($errors['coat_type_id'])): ?><div class="field-err"><?= e($errors['coat_type_id']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="grid">
    <div>
      <label for="birth_date">تاريخ الميلاد</label>
      <input id="birth_date" name="birth_date" class="in l" type="date" dir="ltr" max="<?= e($today) ?>"
             value="<?= e($value('birth_date')) ?>">
      <?php if (isset($errors['birth_date'])): ?><div class="field-err"><?= e($errors['birth_date']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="deceased_on">تاريخ الوفاة</label>
      <input id="deceased_on" name="deceased_on" class="in l" type="date" dir="ltr" max="<?= e($today) ?>"
             value="<?= e($value('deceased_on')) ?>">
      <div class="hint">اتركه فاضي لو الحيوان على قيد الحياة.</div>
      <?php if (isset($errors['deceased_on'])): ?><div class="field-err"><?= e($errors['deceased_on']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="grid">
    <div>
      <label for="microchip_no">رقم المايكروشيب</label>
      <input id="microchip_no" name="microchip_no" class="in l" type="text" dir="ltr" maxlength="20"
             inputmode="latin" spellcheck="false" value="<?= e($value('microchip_no')) ?>">
      <?php if (isset($errors['microchip_no'])): ?><div class="field-err"><?= e($errors['microchip_no']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="microchip_registry_id">جهة تسجيل المايكروشيب</label>
      <select id="microchip_registry_id" name="microchip_registry_id" class="in">
        <option value="">— غير محددة —</option>
        <?php foreach ($registries as $m): ?>
          <option value="<?= e((string)(int)$m['id']) ?>" <?= e($selReg((int)$m['id'])) ?>><?= e($m['name_ar']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php if (isset($errors['microchip_registry_id'])): ?><div class="field-err"><?= e($errors['microchip_registry_id']) ?></div><?php endif; ?>
    </div>
  </div>

  <div class="grid">
    <div>
      <label for="temperament">الطبع</label>
      <input id="temperament" name="temperament" class="in" type="text" maxlength="100" value="<?= e($value('temperament')) ?>">
      <?php if (isset($errors['temperament'])): ?><div class="field-err"><?= e($errors['temperament']) ?></div><?php endif; ?>
    </div>
    <div>
      <label class="check">
        <input type="checkbox" name="neutered" value="1" <?= e($checked('neutered') ? 'checked' : '') ?>> معقّم
      </label>
      <label class="check">
        <input type="checkbox" name="birth_date_approx" value="1" <?= e($checked('birth_date_approx') ? 'checked' : '') ?>> تاريخ الميلاد تقريبي
      </label>
    </div>
  </div>

  <label for="notes">ملاحظات</label>
  <textarea id="notes" name="notes" class="in ta" rows="4" maxlength="2000"><?= e($value('notes')) ?></textarea>
  <?php if (isset($errors['notes'])): ?><div class="field-err"><?= e($errors['notes']) ?></div><?php endif; ?>

  <button type="submit" class="btn">حفظ</button>
</form>
