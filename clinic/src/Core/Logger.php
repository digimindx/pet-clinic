<?php
declare(strict_types=1);

namespace Clinic\Core;

use Throwable;

/** JSON-lines log in storage/logs/app-YYYY-MM-DD.log. Never logs secrets: keys that look like one are masked. */
final class Logger
{
    private const SECRET_KEYS = '/pass|secret|token|csrf|cookie|authorization|key/i';

    public function __construct(private string $dir)
    {
    }

    /** @param array<string,mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        $line = json_encode([
            'ts' => gmdate('c'),
            'level' => $level,
            'msg' => $message,
            'ctx' => $this->scrub($context),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }
        $file = $this->dir . '/app-' . gmdate('Y-m-d') . '.log';
        if (@file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('clinic: cannot write ' . $file . ' : ' . $message);
        }
    }

    public function info(string $m, array $c = []): void
    {
        $this->log('info', $m, $c);
    }

    public function warning(string $m, array $c = []): void
    {
        $this->log('warning', $m, $c);
    }

    public function error(string $m, array $c = []): void
    {
        $this->log('error', $m, $c);
    }

    public function exception(Throwable $e, string $ref, array $c = []): void
    {
        $this->error($e->getMessage(), $c + [
            'ref' => $ref,
            'class' => get_class($e),
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
            'trace' => array_slice(array_map(static fn($f) => (isset($f['class']) ? $f['class'] . '::' : '') . ($f['function'] ?? '?') . '@' . basename((string)($f['file'] ?? '')) . ':' . ($f['line'] ?? 0), $e->getTrace()), 0, 12),
        ]);
    }

    private function scrub(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_KEYS, $k)) {
                $out[$k] = '[masked]';
            } elseif (is_array($v)) {
                $out[$k] = $this->scrub($v);
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
