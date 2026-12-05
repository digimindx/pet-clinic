<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * Turns user text into a safe LIKE pattern. The escape character is '#' because it needs no quoting
 * inside a SQL string literal on MySQL, PostgreSQL and SQLite alike:
 *     WHERE name LIKE ? ESCAPE '#'
 * The value is always bound as a parameter; this class only neutralises %, _ and # so a user
 * typing "50%" searches for the text instead of matching everything.
 */
final class Like
{
    public const ESCAPE = '#';

    public static function contains(string $s): string
    {
        return '%' . self::quote($s) . '%';
    }

    public static function startsWith(string $s): string
    {
        return self::quote($s) . '%';
    }

    private static function quote(string $s): string
    {
        return strtr($s, ['#' => '##', '%' => '#%', '_' => '#_']);
    }
}
