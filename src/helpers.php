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
function ar_date(DateTimeInterface $d): string
{
    $days = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $months = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    return $days[(int)$d->format('w')] . ' ' . (int)$d->format('j') . ' ' . $months[(int)$d->format('n') - 1];
}
