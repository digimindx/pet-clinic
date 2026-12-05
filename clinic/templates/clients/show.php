<?php
/**
 * One client: their details, their animals, and each animal's visit list.
 * @var array<string,mixed> $client
 * @var list<array<string,mixed>> $animals
 * @var array<int,list<array<string,mixed>>> $visits  patient_id => visits
 * @var int $visitTotal @var int $visitsPerAnimal
 * @var bool $canWrite @var bool $canWriteAnimal @var bool $canVisit @var string $clinicTz
 */
?>
<div class="pagehead">
  <h2><?= e($client['full_name']) ?>
    <?php if ((string)$client['status'] === 'active'): ?>
      <span class="tag">نشط</span>
    <?php else: ?>
      <span class="tag off">غير نشط</span>
    <?php endif; ?>
  </h2>
  <div class="actions">
    <?php if ($canWrite): ?>
      <form method="post" action="<?= e(url('/clients/' . (int)$client['id'] . '/status')) ?>">
        <?= e(csrf_field()) ?>
        <input type="hidden" name="status" value="<?= e((string)$client['status'] === 'active' ? 'inactive' : 'active') ?>">
        <button type="submit" class="btn s"><?= e((string)$client['status'] === 'active' ? 'تحويل لغير نشط' : 'إرجاعه نشط') ?></button>
      </form>
      <a class="btn s" href="<?= e(url('/clients/' . (int)$client['id'] . '/edit')) ?>">تعديل العميل</a>
    <?php endif; ?>
    <?php if ($canWriteAnimal): ?>
      <a class="btn" href="<?= e(url('/clients/' . (int)$client['id'] . '/animals/new')) ?>">+ إضافة حيوان</a>
    <?php endif; ?>
    <?php if (can('appointment.write')): ?>
      <a class="btn s" href="<?= e(url('/appointments/new?owner_id=' . (int)$client['id'])) ?>">حجز موعد</a>
    <?php endif; ?>
  </div>
</div>

<section class="card">
  <div class="grid">
    <div><span class="muted">الموبايل</span><div><a class="callbtn" href="tel:<?= e($client['phone_mobile']) ?>"><span class="ico" aria-hidden="true">☎</span><?= e($client['phone_mobile']) ?></a></div></div>
    <div><span class="muted">رقم آخر</span><div class="l"><?= e($client['phone_alt'] ?? '—') ?></div></div>
    <div><span class="muted">البريد</span><div class="l"><?= e($client['email'] ?? '—') ?></div></div>
    <div><span class="muted">مسجّل من</span><div><?= e((string)$client['registered_on']) ?></div></div>
  </div>
  <?php if (!empty($client['address'])): ?>
    <div class="mt"><span class="muted">العنوان</span><div><?= e($client['address']) ?></div></div>
  <?php endif; ?>
  <?php if (!empty($client['notes'])): ?>
    <div class="mt"><span class="muted">ملاحظات</span><div class="prewrap"><?= e($client['notes']) ?></div></div>
  <?php endif; ?>
</section>

<h3 class="sechead">الحيوانات (<?= e((string)count($animals)) ?>)
  <span class="muted"><?= e(ar_count($visitTotal, 'زيارة واحدة', 'زيارتان', 'زيارات', 'زيارة')) ?> في السجل</span>
</h3>

<?php if ($animals === []): ?>
  <section class="card">
    <p class="empty">مفيش حيوانات مسجّلة للعميل ده.
      <?php if ($canWriteAnimal): ?>
        <a href="<?= e(url('/clients/' . (int)$client['id'] . '/animals/new')) ?>">أضف أول حيوان</a>.
      <?php endif; ?>
    </p>
  </section>
<?php else: ?>
  <?php foreach ($animals as $a): ?>
    <?php require __DIR__ . '/_animal.php'; ?>
  <?php endforeach; ?>
<?php endif; ?>
