<?php
/**
 * الأدوار والصلاحيات: pick a role, edit its permissions, save.
 * @var list<array<string,mixed>> $roles @var array<string,mixed> $current @var array<int,int> $counts
 * @var list<array{label:string,items:list<array<string,mixed>>}> $groups @var bool $isOwnerRole @var ?string $error
 */
?>
<div class="pagehead">
  <h2>الأدوار والصلاحيات</h2>
  <a class="btn s" href="<?= e(url('/settings/users')) ?>">المستخدمون</a>
</div>

<?php if (!empty($error)): ?><div class="alert err" role="alert"><?= e($error) ?></div><?php endif; ?>

<p class="muted">
  اختار الدور، عدّل صلاحياته، واحفظ. التغيير بيسري على كل مستخدمي الدور من أول نقرة بعد الحفظ.
  الصلاحية بتتقرأ من الدور بس، فمفيش صلاحيات فردية لحد الآن.
</p>

<div class="row">
  <?php foreach ($roles as $r): ?>
    <?php $isCurrent = (int)$r['id'] === (int)$current['id']; ?>
    <a class="btn s sm<?= e($isCurrent ? ' on' : '') ?>" href="<?= e(url('/settings/roles?role=' . (int)$r['id'])) ?>"><?= e($r['name_ar']) ?> · <?= e((string)(int)($counts[(int)$r['id']] ?? 0)) ?></a>
  <?php endforeach; ?>
</div>

<form class="form perms" method="post" action="<?= e(url('/settings/roles')) ?>">
  <?= e(csrf_field()) ?>
  <input type="hidden" name="role_id" value="<?= e((string)(int)$current['id']) ?>">

  <div class="card">
    <div class="sechead">
      <b>صلاحيات دور <?= e($current['name_ar']) ?></b>
      <span class="muted"><?= e((string)(int)($counts[(int)$current['id']] ?? 0)) ?> مستخدم على الدور ده</span>
    </div>
    <?php if ($isOwnerRole): ?>
      <div class="alert warn">دور مالك العيادة: صلاحية إدارة المستخدمين ثابتة معاه، عشان مايتقفلش عليك الوصول للشاشة دي.</div>
    <?php endif; ?>
    <p class="muted">كل تصنيف في كارت لوحده، وكل صلاحية في سطر: المربع، الاسم بالعربي، والاسم الإنجليزي تحته.</p>
  </div>

  <div class="permcards">
  <?php foreach ($groups as $g): ?>
    <?php $wide = count($g['items']) > 6; ?>
    <section class="card permcard<?= e($wide ? ' wide' : '') ?>">
      <h3 class="permhead"><?= e($g['label']) ?></h3>
      <ul class="permlist">
        <?php foreach ($g['items'] as $it): ?>
          <li class="permrow<?= e($it['on'] ? ' on' : '') ?>">
            <label class="check">
              <input type="checkbox" name="permissions[]" value="<?= e((string)(int)$it['id']) ?>"
                     <?= e($it['on'] ? 'checked' : '') ?> <?= e($it['locked'] ? 'disabled' : '') ?>>
              <span class="permtext">
                <span class="permlabel"><?= e($it['label']) ?></span>
                <span class="hint l"><?= e($it['code']) ?></span>
              </span>
            </label>
            <?php if ($it['locked']): ?><input type="hidden" name="permissions[]" value="<?= e((string)(int)$it['id']) ?>"><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endforeach; ?>
  </div>

  <p><button type="submit" class="btn">حفظ صلاحيات الدور</button></p>
</form>
