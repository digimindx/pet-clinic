<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * Fixed-window counter per key, one small file each in storage/ratelimit (flock-protected).
 * Works the same on every engine and on shared hosting. Keys are hashed, so no IP or username is stored in clear.
 */
final class RateLimiter
{
    public function __construct(private string $dir)
    {
    }

    /** @return array{0:bool,1:int} [allowed, secondsUntilReset] */
    public function hit(string $key, int $limit, int $windowSeconds): array
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            return [true, 0]; // cannot count: fail open for availability, the login lockout still applies
        }
        $now = Clock::now()->getTimestamp();
        $file = $this->dir . '/' . hash('sha256', $key) . '.json';
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return [true, 0];
        }
        flock($fh, LOCK_EX);
        $raw = stream_get_contents($fh);
        $d = $raw !== '' && $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($d) || $now - (int)$d['start'] >= $windowSeconds) {
            $d = ['start' => $now, 'count' => 0];
        }
        $d['count']++;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($d));
        flock($fh, LOCK_UN);
        fclose($fh);
        if (random_int(1, 200) === 1) {
            $this->sweep($now);
        }
        $retry = max(1, $windowSeconds - ($now - (int)$d['start']));
        return [$d['count'] <= $limit, $retry];
    }

    private function sweep(int $now): void
    {
        foreach (glob($this->dir . '/*.json') ?: [] as $f) {
            if ($now - (int)@filemtime($f) > 86400) {
                @unlink($f);
            }
        }
    }
}
