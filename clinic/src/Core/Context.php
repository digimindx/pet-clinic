<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * The "current request" registry that lets helpers like can() and e() work inside templates.
 * Set once per request by Kernel, cleared at the end. This is the only global state in the app.
 */
final class Context
{
    public static ?Request $request = null;
    public static ?Gate $gate = null;
    public static ?Csrf $csrf = null;
    /** @var array<string,mixed>|null */
    public static ?array $user = null;
    public static ?Config $config = null;
    public static ?Session $session = null;

    public static function reset(): void
    {
        self::$request = self::$gate = self::$csrf = self::$user = self::$session = null;
    }
}
