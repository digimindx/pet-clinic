<?php
/** @var string $today @var int $clientCount @var int $animalCount @var int $appointmentCount @var list<array<string,mixed>> $todayAppointments @var array<string,string> $statusLabels */
?>
<h2>اليوم · <?= e($today) ?></h2>
<div class="row kpis">
  <div class="kpi"><span class="muted">العملاء النشطون</span><b data-kpi="clients"><?= e((string)$clientCount) ?></b></div>
  <div class="kpi"><span class="muted">الحيوانات</span><b data-kpi="animals"><?= e((string)$animalCount) ?></b></div>
  <div class="kpi"><span class="muted">مواعيد اليوم</span><b data-kpi="appointments"><?= e((string)$appointmentCount) ?></b></div>
  <div class="kpi"><span class="muted">زيارات مفتوحة</span><b>—</b></div>
  <div class="kpi"><span class="muted">إيراد اليوم</span><b>—</b></div>
  <div class="kpi"><span class="muted">مديونيات</span><b>—</b></div>
</div>
<div class="row">
  <section class="card col wide">
    <b>مواعيد اليوم</b>
    <div class="tablewrap"><table class="stack">
      <thead><tr><th>الوقت</th><th>العميل / الحيوان</th><th>السبب</th><th>الطبيب</th><th>الحالة</th></tr></thead>
      <tbody>
      <?php if ($todayAppointments === []): ?>
        <tr><td colspan="5" class="empty">مفيش مواعيد النهارده. الحجز من صفحة العميل أو من شاشة المواعيد.</td></tr>
      <?php else: ?>
        <?php foreach ($todayAppointments as $a): ?>
          <tr>
            <td class="nowrap" data-label="الوقت"><a href="<?= e(url('/appointments')) ?>"><?= e($a['time']) ?></a></td>
            <td data-label="العميل / الحيوان">
              <a href="<?= e(url('/clients/' . (int)$a['owner_id'])) ?>"><?= e((string)$a['owner_name']) ?></a>
              <?php if ((string)($a['patient_name'] ?? '') !== ''): ?><div class="muted"><?= e((string)$a['patient_name']) ?></div><?php endif; ?>
            </td>
            <td data-label="السبب"><?= e((string)($a['reason'] ?? '')) ?></td>
            <td data-label="الطبيب"><?= e((string)($a['vet_name'] ?? '')) ?></td>
            <td data-label="الحالة"><span class="tag<?= e((string)$a['status'] === 'booked' ? '' : ' off') ?>"><?= e($statusLabels[(string)$a['status']] ?? (string)$a['status']) ?></span></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
      </tbody>
    </table></div>
  </section>
  <section class="card col">
    <b>تنبيهات</b>
    <p class="empty">لا توجد تنبيهات.</p>
  </section>
</div>
