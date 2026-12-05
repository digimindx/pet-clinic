<?php
/**
 * Client form, used for both "new" and "edit".
 * @var ?array<string,mixed> $client @var array<string,string> $errors @var array<string,mixed> $old @var string $action
 */
$value = static function (string $k) use ($client, $old): string {
    if (array_key_exists($k, $old)) {
        return (string)$old[$k];
    }
    return $client !== null ? (string)($client[$k] ?? '') : '';
};
$heading = $client === null ? 'عميل جديد' : 'تعديل العميل';
$back = $client === null ? url('/clients') : url('/clients/' . (int)$client['id']);
?>
<div class="pagehead">
  <h2><?= e($heading) ?></h2>
  <a class="btn s" href="<?= e($back) ?>">رجوع</a>
</div>

<?php if ($client !== null): ?>
  <p class="muted">مسجّل عندنا من <?= e((string)$client['registered_on']) ?> · رقم العميل <?= e((string)(int)$client['id']) ?></p>
<?php endif; ?>

<form class="card form" method="post" action="<?= e($action) ?>">
  <?= e(csrf_field()) ?>

  <label for="full_name">اسم العميل <span class="req">*</span></label>
  <input id="full_name" name="full_name" class="in" type="text" maxlength="255" required
         value="<?= e($value('full_name')) ?>" <?= e($client === null ? 'autofocus' : '') ?>>
  <?php if (isset($errors['full_name'])): ?><div class="field-err"><?= e($errors['full_name']) ?></div><?php endif; ?>

  <div class="grid">
    <div>
      <label for="phone_mobile">الموبايل <span class="req">*</span></label>
      <input id="phone_mobile" name="phone_mobile" class="in l" type="tel" dir="ltr" inputmode="tel" maxlength="20" required
             value="<?= e($value('phone_mobile')) ?>">
      <?php if (isset($errors['phone_mobile'])): ?><div class="field-err"><?= e($errors['phone_mobile']) ?></div><?php endif; ?>
    </div>
    <div>
      <label for="phone_alt">رقم آخر</label>
      <input id="phone_alt" name="phone_alt" class="in l" type="tel" dir="ltr" inputmode="tel" maxlength="20"
             value="<?= e($value('phone_alt')) ?>">
      <?php if (isset($errors['phone_alt'])): ?><div class="field-err"><?= e($errors['phone_alt']) ?></div><?php endif; ?>
    </div>
  </div>

  <label for="email">البريد الإلكتروني</label>
  <input id="email" name="email" class="in l" type="email" dir="ltr" maxlength="255" value="<?= e($value('email')) ?>">
  <?php if (isset($errors['email'])): ?><div class="field-err"><?= e($errors['email']) ?></div><?php endif; ?>

  <label for="address">العنوان</label>
  <input id="address" name="address" class="in" type="text" maxlength="1000" value="<?= e($value('address')) ?>">
  <?php if (isset($errors['address'])): ?><div class="field-err"><?= e($errors['address']) ?></div><?php endif; ?>

  <label for="notes">ملاحظات</label>
  <textarea id="notes" name="notes" class="in ta" maxlength="2000" rows="4"><?= e($value('notes')) ?></textarea>
  <?php if (isset($errors['notes'])): ?><div class="field-err"><?= e($errors['notes']) ?></div><?php endif; ?>

  <button type="submit" class="btn">حفظ</button>
</form>
