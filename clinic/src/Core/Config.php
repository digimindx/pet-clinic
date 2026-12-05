<?php
declare(strict_types=1);

namespace Clinic\Core;

/** Read-only settings: defaults, then config/app.php, plus the database block from config/database.php. */
final class Config
{
    /** @param array<string,mixed> $data */
    private function __construct(private array $data, public readonly string $root)
    {
    }

    public static function defaults(): array
    {
        return [
            'debug' => false,                  // true shows exception details on the error page: development only
            'clinic_slug' => 'main',           // which clinic this installation serves (tenant-ready: one row in clinics)
            'trusted_proxies' => [],           // IPs allowed to set X-Forwarded-For / X-Forwarded-Proto
            'session' => [
                'idle_minutes' => 30,          // overridden per clinic by settings.session_idle_minutes after login
                'absolute_hours' => 12,        // overridden by settings.session_absolute_hours
            ],
            'login' => [
                'max_failures' => 5,           // wrong passwords before the account/username is locked
                'lock_minutes' => 15,
                'ip_limit' => 20,              // login POSTs per IP per window
                'ip_window_seconds' => 300,
            ],
            'rate_limit' => [
                'limit' => 600,                // requests per IP per window, all routes
                'window_seconds' => 60,
            ],
            'password_min_length' => 12,
            'hsts' => true,                    // Strict-Transport-Security, only sent over HTTPS
        ];
    }

    /** @param array<string,mixed>|null $database */
    public static function load(string $root, ?array $override = null): self
    {
        $data = self::defaults();
        $file = $root . '/config/app.php';
        if (is_file($file)) {
            $user = require $file;
            if (is_array($user)) {
                $data = array_replace_recursive($data, $user);
            }
        }
        if ($override !== null) {
            $data = array_replace_recursive($data, $override);
        }
        $dbFile = $root . '/config/database.php';
        if (!isset($data['database']) && is_file($dbFile)) {
            $db = require $dbFile;
            if (is_array($db)) {
                if (($db['driver'] ?? '') === 'sqlite' && isset($db['path']) && !preg_match('~^([A-Za-z]:)?[\\\\/]~', (string)$db['path'])) {
                    $db['path'] = $root . '/' . $db['path'];
                }
                $data['database'] = $db;
            }
        }
        return new self($data, $root);
    }

    public function has(string $key): bool
    {
        return $this->get($key, "\0none") !== "\0none";
    }

    /** Dotted lookup: get('login.max_failures', 5). */
    public function get(string $key, mixed $default = null): mixed
    {
        $v = $this->data;
        foreach (explode('.', $key) as $part) {
            if (!is_array($v) || !array_key_exists($part, $v)) {
                return $default;
            }
            $v = $v[$part];
        }
        return $v;
    }

    public function path(string $rel): string
    {
        $rel = ltrim($rel, '/');
        $storage = $this->get('storage_dir');
        if (is_string($storage) && ($rel === 'storage' || strncmp($rel, 'storage/', 8) === 0)) {
            return rtrim($storage, '/') . substr($rel, 7); // tests and unusual hosts can move storage/ elsewhere
        }
        return $this->root . '/' . $rel;
    }
}
