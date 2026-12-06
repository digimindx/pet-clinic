<?php
declare(strict_types=1);

/**
 * Template and app helpers. Kept few and small on purpose.
 *   e($v)         escape for HTML text and attribute values (the ONLY way to print data)
 *   url($path)    app URL that works at the domain root and in a subdirectory
 *   asset($path)  URL of a file in public/assets
 *   can(...$p)    does the current user hold any of these permissions
 *   csrf_field()  hidden input with the CSRF token
 *   raw($html)    mark trusted HTML (internal use: layout content)
 */

use Clinic\Core\Context;
use Clinic\Core\Html;
use Clinic\Core\Clock;

function e(mixed $v): string
{
    if ($v instanceof Html) {
        return $v->html;
    }
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

function raw(string $html): Html
{
    return new Html($html);
}

function url(string $path = '/'): string
{
    $base = Context::$request?->basePath ?? '';
    return $base . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    return url('assets/' . ltrim($path, '/'));
}

function can(string ...$permissions): bool
{
    return Context::$gate !== null && Context::$gate->can(...$permissions);
}

/**
 * المواعيد: الطبيب يشوف مواعيده هو بس. اللي معاه appointment.read_all (مدير النظام والمدير) بيشوف الكل.
 * بيرجع id الطبيب اللي الفلترة عليه، أو null لما المستخدم يشوف كل الأطباء.
 */
function appt_scope(): ?int
{
    return can('appointment.read_all') ? null : (int)(Context::$user['id'] ?? 0);
}

/**
 * الفحوصات: الأدمن (visit.read_all) هو الوحيد اللي بيشوف فحوصات كل الأطباء.
 * الطبيب بيشوف فحوصاته هو بس، حتى لو معاه visit.read_clinical.
 * اللي معاه visit.read بس (الاستقبال) بيشوف إن فيه فحص وبياناته الأساسية، من غير أي نص طبي.
 * بيرجع id الطبيب اللي الفلترة عليه، أو null لما المستخدم يشوف الكل.
 */
function visit_scope(): ?int
{
    if (can('visit.read_all')) {
        return null;
    }
    if (can('visit.read_clinical')) {
        return (int)(Context::$user['id'] ?? 0);
    }
    return null;
}

function csrf_field(): Html
{
    $t = Context::$csrf?->token() ?? '';
    return new Html('<input type="hidden" name="_csrf" value="' . e($t) . '">');
}

/** First $n characters (UTF-8 safe, works without mbstring). */
function str_cut(string $s, int $n): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $n, 'UTF-8');
    }
    return implode('', array_slice(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, $n));
}

/** "الجمعة 4 ديسمبر" from a DateTimeInterface already in the clinic's timezone. */
/**
 * تاريخ مخزّن كـ Y-m-d، بيتعرض بالشهر العربي. بيرجع النص زي ما هو لو القيمة مش تاريخ صالح.
 */
function ar_date_str(?string $ymd): string
{
    if ($ymd === null || trim($ymd) === '') {
        return '—';
    }
    try {
        return ar_date(new DateTimeImmutable(substr(trim($ymd), 0, 10)));
    } catch (Throwable) {
        return $ymd;
    }
}

function ar_date(DateTimeInterface $d): string
{
    $days = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $months = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    return $days[(int)$d->format('w')] . ' ' . (int)$d->format('j') . ' ' . $months[(int)$d->format('n') - 1];
}

/**
 * A UTC timestamp from the database, shown in the clinic's timezone: dt_local($visit['visit_at'], $clinicTz).
 * Returns — for an empty value, so a table never shows a blank cell.
 */
function dt_local(?string $utc, string $tz, string $format = 'Y-m-d'): string
{
    if ($utc === null || $utc === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($tz))
            ->format($format);
    } catch (Throwable) {
        return '—';
    }
}

/**
 * A clock the clinic can read: 12-hour with an explicit ص/م — 9:30 ص، 12:05 م، 1:00 م.
 * Western digits, like the rest of the screen (dates, phones), and a real marker instead of a bare 09:30,
 * because «09:30» tells nobody whether the appointment is morning or evening.
 * Display only: everything stays stored as UTC 'Y-m-d H:i:s'.
 */
function ar_time(DateTimeInterface $t): string
{
    $h = (int)$t->format('G');
    $h12 = $h % 12;
    if ($h12 === 0) {
        $h12 = 12;
    }
    return $h12 . ':' . str_pad((string)(int)$t->format('i'), 2, '0', STR_PAD_LEFT) . ' ' . ($h < 12 ? 'ص' : 'م');
}

/**
 * The same clock as one isolated unit: <bdi dir="ltr">9:30 ص</bdi>. A time standing alone in an RTL cell
 * gets its ص pushed to the wrong side of the digits by the bidi algorithm, which is exactly the kind of
 * ambiguity this whole change is about. Use this for a time in a table cell; use ar_time() inside prose.
 */
function ar_time_html(DateTimeInterface $t): Html
{
    return new Html('<bdi dir="ltr">' . e(ar_time($t)) . '</bdi>');
}

/**
 * «من 9:30 ص إلى 10:00 ص»: the range written as Arabic words, so a right-to-left reader cannot
 * take the end for the start. Never print a bare "HH:MM – HH:MM" in an RTL page.
 */
function ar_time_range(DateTimeInterface $from, DateTimeInterface $to): string
{
    return 'من ' . ar_time($from) . ' إلى ' . ar_time($to);
}

/**
 * A UTC timestamp as «2026-12-05 · 9:30 ص» — a date that carries a time always says ص/م — kept together
 * as one left-to-right unit so the date, the dot and the clock cannot be reordered on an RTL page.
 * Returns — for an empty value, so a table never shows a blank cell.
 */
function ar_datetime(?string $utc, string $tz): Html
{
    if ($utc === null || $utc === '') {
        return new Html('—');
    }
    try {
        $t = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($tz));
    } catch (Throwable) {
        return new Html('—');
    }
    return new Html('<bdi dir="ltr">' . e($t->format('Y-m-d') . ' · ' . ar_time($t)) . '</bdi>');
}

/** Arabic counting: 1 سنة, 2 سنتين, 3 سنوات, 11 سنة. */
function ar_count(int $n, string $one, string $two, string $few, string $many): string
{
    if ($n === 1) {
        return $one;
    }
    if ($n === 2) {
        return $two;
    }
    return $n . ' ' . ($n >= 3 && $n <= 10 ? $few : $many);
}

/** "3 سنوات و4 شهور" from a birth date (Y-m-d), or '' when it is unknown. */
function ar_age(?string $birth, bool $approx = false): string
{
    if ($birth === null || $birth === '') {
        return '';
    }
    $b = DateTimeImmutable::createFromFormat('!Y-m-d', $birth, new DateTimeZone('UTC'));
    if (!$b instanceof DateTimeImmutable) {
        return '';
    }
    $now = Clock::now();
    if ($b > $now) {
        return '';
    }
    $d = $b->diff($now);
    $parts = [];
    if ((int)$d->y > 0) {
        $parts[] = ar_count((int)$d->y, 'سنة', 'سنتين', 'سنوات', 'سنة');
    }
    if ((int)$d->m > 0) {
        $parts[] = ar_count((int)$d->m, 'شهر', 'شهرين', 'شهور', 'شهر');
    }
    if ($parts === []) {
        return 'أقل من شهر';
    }
    return ($approx ? '≈ ' : '') . implode(' و', $parts);
}
