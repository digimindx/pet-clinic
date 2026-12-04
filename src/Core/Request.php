<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * One HTTP request as plain data. Built from PHP globals in production, or by make() in tests.
 * `path` is relative to the folder the app lives in, so the same code works at the domain root and in a subdirectory.
 */
final class Request
{
    /** @var array<string,mixed> Filled by the pipeline: route, params, user, input, flags. */
    public array $attrs = [];

    /**
     * @param array<string,string> $query
     * @param array<string,mixed> $post
     * @param array<string,string> $cookies
     * @param array<string,mixed> $server
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $basePath,
        public readonly array $query,
        public readonly array $post,
        public readonly array $cookies,
        public readonly array $server,
        private array $trustedProxies = [],
    ) {
    }

    /** @param array<string,mixed> $trustedProxies */
    public static function fromGlobals(array $trustedProxies = []): self
    {
        $server = $_SERVER;
        $uri = (string)($server['REQUEST_URI'] ?? '/');
        $rawPath = (string)parse_url($uri, PHP_URL_PATH);
        $script = (string)($server['SCRIPT_NAME'] ?? '/index.php');
        // /clinic/public/index.php -> base /clinic/public. Under the built-in server with a router script,
        // SCRIPT_NAME can be the request path itself, so only trust it when it really ends in /index.php.
        $base = substr($script, -10) === '/index.php' ? rtrim(substr($script, 0, -10), '/') : '';
        if ($base !== '' && strncmp($rawPath, $base, strlen($base)) !== 0) {
            $base = '';
        }
        return self::make((string)($server['REQUEST_METHOD'] ?? 'GET'), substr($rawPath, strlen($base)) ?: '/', $base,
            $_GET, $_POST, $_COOKIE, $server, $trustedProxies);
    }

    /** @param array<string,mixed> $post */
    public static function make(string $method, string $rawPath, string $base = '', array $query = [], array $post = [], array $cookies = [], array $server = [], array $trustedProxies = []): self
    {
        $path = rawurldecode($rawPath);
        if (!preg_match('//u', $path) || strpbrk($path, "\0\r\n") !== false) {
            throw new HttpException(400, 'Bad path');
        }
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        $path = preg_replace('~/{2,}~', '/', $path) ?? $path;
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }
        $server += ['REMOTE_ADDR' => '127.0.0.1'];
        return new self(strtoupper($method), $path, $base, $query, $post, $cookies, $server, $trustedProxies);
    }

    public function header(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $v = $this->server[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    private function fromTrustedProxy(): bool
    {
        return in_array((string)$this->server['REMOTE_ADDR'], $this->trustedProxies, true);
    }

    public function ip(): string
    {
        $ip = (string)$this->server['REMOTE_ADDR'];
        if ($this->fromTrustedProxy() && ($xff = $this->header('X-Forwarded-For')) !== null) {
            $parts = array_map('trim', explode(',', $xff));
            for ($i = count($parts) - 1; $i >= 0; $i--) {
                if (filter_var($parts[$i], FILTER_VALIDATE_IP) && !in_array($parts[$i], $this->trustedProxies, true)) {
                    return $parts[$i];
                }
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public function isHttps(): bool
    {
        $https = $this->server['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string)$https) !== 'off') {
            return true;
        }
        return $this->fromTrustedProxy() && strtolower((string)$this->header('X-Forwarded-Proto')) === 'https';
    }

    public function host(): string
    {
        return strtolower((string)($this->server['HTTP_HOST'] ?? $this->server['SERVER_NAME'] ?? 'localhost'));
    }

    public function isSafeMethod(): bool
    {
        return in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** Absolute-path URL inside the app: url('/login') -> /clinic/public/login. */
    public function url(string $path = '/'): string
    {
        return $this->basePath . '/' . ltrim($path, '/');
    }
}
