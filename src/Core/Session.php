<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * Server-side session on PHP's native files handler, but the cookie is handled here, not by PHP
 * (use_cookies=0). That gives full control of Set-Cookie (__Host- prefix, Secure, HttpOnly, SameSite),
 * makes the fixation defence explicit, and lets the whole thing run from the CLI in tests.
 * Session files live in storage/sessions (outside the web root).
 */
final class Session
{
    private bool $started = false;
    private bool $regenerated = false;
    private bool $destroyed = false;
    private string $incomingId = '';
    private bool $https = false;
    private string $base = '';
    private int $idleSeconds;
    private int $absoluteSeconds;

    public function __construct(private Config $config)
    {
        $this->idleSeconds = (int)$config->get('session.idle_minutes', 30) * 60;
        $this->absoluteSeconds = (int)$config->get('session.absolute_hours', 12) * 3600;
    }

    public function cookieName(): string
    {
        return $this->https ? '__Host-clinic_sid' : 'clinic_sid';
    }

    public function started(): bool
    {
        return $this->started;
    }

    /** Opens the session for this request. Returns false if the cookie was valid but the session had timed out. */
    public function start(Request $req): bool
    {
        $this->https = $req->isHttps();
        $this->base = $req->basePath;
        $this->regenerated = $this->destroyed = false;
        $dir = $this->config->path('storage/sessions');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create storage/sessions');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ini_set('session.use_cookies', '0');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string)($this->absoluteSeconds + 3600));
        session_save_path($dir);
        session_cache_limiter('');
        $cookie = $req->cookies[$this->cookieName()] ?? '';
        $this->incomingId = is_string($cookie) && preg_match('/^[A-Za-z0-9,-]{22,128}$/', $cookie) ? $cookie : '';
        if ($this->incomingId !== '') {
            session_id($this->incomingId);
        } else {
            session_id('');
        }
        session_start();
        $this->started = true;
        $now = Clock::now()->getTimestamp();
        $expired = false;
        if (isset($_SESSION['_created'])) {
            if ($now - (int)$_SESSION['_last'] > $this->idleSeconds || $now - (int)$_SESSION['_created'] > $this->absoluteSeconds) {
                $expired = true;
                $this->destroy();
                session_start();
                $this->started = true;
            }
        }
        if (!isset($_SESSION['_created'])) {
            $_SESSION['_created'] = $now;
        }
        $_SESSION['_prev'] = (int)($_SESSION['_last'] ?? $now);
        $_SESSION['_last'] = $now;
        return !$expired;
    }

    /** Close without touching the cookie (used when the request ends in an exception). */
    public function abort(): void
    {
        if ($this->started) {
            session_write_close();
            $this->started = false;
        }
    }

    /** Tighten the timeouts with the clinic's own settings (called after the user is known). Returns false if exceeded. */
    public function enforce(int $idleMinutes, int $absoluteHours): bool
    {
        $now = Clock::now()->getTimestamp();
        $created = (int)($_SESSION['_created'] ?? $now);
        $last = (int)($_SESSION['_prev'] ?? $now);
        return !($now - $created > $absoluteHours * 3600 || $now - $last > $idleMinutes * 60);
    }

    public function get(string $k, mixed $d = null): mixed
    {
        return $_SESSION[$k] ?? $d;
    }

    public function set(string $k, mixed $v): void
    {
        $_SESSION[$k] = $v;
    }

    public function forget(string $k): void
    {
        unset($_SESSION[$k]);
    }

    /** New session id, old one deleted. Call on login and on any privilege change. */
    public function regenerate(): void
    {
        if ($this->started) {
            session_regenerate_id(true);
            $this->regenerated = true;
        }
    }

    public function destroy(): void
    {
        if ($this->started) {
            $_SESSION = [];
            session_destroy();
            $this->started = false;
            $this->destroyed = true;
        }
    }

    /** One-shot message: flash('error','..') now, pull('error') on the next page. */
    public function flash(string $k, mixed $v): void
    {
        $_SESSION['_flash'][$k] = $v;
    }

    public function pullFlash(string $k, mixed $d = null): mixed
    {
        $v = $_SESSION['_flash'][$k] ?? $d;
        unset($_SESSION['_flash'][$k]);
        return $v;
    }

    /** Write the session and attach the cookie to the response. Call once, at the end of the request. */
    public function commit(Response $res): void
    {
        $opts = ['path' => $this->https ? '/' : ($this->base === '' ? '/' : $this->base . '/'), 'secure' => $this->https, 'httponly' => true, 'samesite' => 'Lax'];
        if ($this->destroyed && !$this->started) {
            $res->cookie($this->cookieName(), '', $opts + ['maxage' => 0, 'expires' => 1]);
            $this->destroyed = false;
            return;
        }
        if (!$this->started) {
            return;
        }
        $id = session_id();
        session_write_close();
        $this->started = false;
        if ($id !== '' && ($id !== $this->incomingId || $this->regenerated)) {
            $res->cookie($this->cookieName(), $id, $opts);
        }
    }
}
