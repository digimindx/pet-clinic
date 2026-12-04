<?php
/** @var string $today */
?>
<h2>اليوم · <?= e($today) ?></h2>
<div class="row kpis">
  <div class="kpi"><span class="muted">مواعيد اليوم</span><b>—</b></div>
  <div class="kpi"><span class="muted">زيارات مفتوحة</span><b>—</b></div>
  <div class="kpi"><span class="muted">إيراد اليوم</span><b>—</b></div>
  <div class="kpi"><span class="muted">مديونيات</span><b>—</b></div>
</div>
<div class="row">
  <section class="card col wide">
    <b>مواعيد اليوم</b>
    <table>
      <thead><tr><th>الوقت</th><th>العميل / الحيوان</th><th>السبب</th><th>الطبيب</th><th>الحالة</th></tr></thead>
      <tbody><tr><td colspan="5" class="empty">لا توجد مواعيد لعرضها بعد. تظهر هنا عند بناء وحدة المواعيد.</td></tr></tbody>
    </table>
  </section>
  <section class="card col">
    <b>تنبيهات</b>
    <p class="empty">لا توجد تنبيهات.</p>
  </section>
</div>
