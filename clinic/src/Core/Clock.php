<?php
declare(strict_types=1);

namespace Clinic\Core;

use DateTimeImmutable;
use DateTimeZone;

/** The only source of "now". Everything is stored in UTC as 'Y-m-d H:i:s'. Tests can freeze or move it. */
final class Clock
{
    private static ?DateTimeImmutable $fixed = null;

    public static function now(): DateTimeImmutable
    {
        return self::$fixed ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Freeze the clock (tests only). Pass null to release. */
    public static function set(?DateTimeImmutable $t): void
    {
        self::$fixed = $t === null ? null : $t->setTimezone(new DateTimeZone('UTC'));
    }

    public static function advance(string $modifier): void
    {
        self::$fixed = self::now()->modify($modifier);
    }

    public static function ts(?DateTimeImmutable $t = null): string
    {
        return ($t ?? self::now())->format('Y-m-d H:i:s');
    }

    /** Timestamp string N seconds from now (negative = past). */
    public static function offset(int $seconds): string
    {
        return self::now()->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')->format('Y-m-d H:i:s');
    }

    public static function parse(?string $dbValue): ?DateTimeImmutable
    {
        if ($dbValue === null || $dbValue === '') {
            return null;
        }
        return new DateTimeImmutable($dbValue, new DateTimeZone('UTC'));
    }
}
