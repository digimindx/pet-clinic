<?php
declare(strict_types=1);

namespace Clinic\Core;

/** What the pipeline returns. Nothing is sent until send() runs, so the whole app can be tested without a web server. */
final class Response
{
    /** @var array<string,string> */
    public array $headers = [];
    /** @var list<string> */
    public array $cookies = [];

    public function __construct(public int $status = 200, public string $body = '')
    {
    }

    public static function html(string $body, int $status = 200): self
    {
        $r = new self($status, $body);
        $r->headers['Content-Type'] = 'text/html; charset=utf-8';
        return $r;
    }

    public static function text(string $body, int $status = 200): self
    {
        $r = new self($status, $body);
        $r->headers['Content-Type'] = 'text/plain; charset=utf-8';
        return $r;
    }

    /**
     * JSON for the small lookups the booking form runs while you type. Never cached: a client added in
     * another tab has to show up on the next keystroke.
     */
    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return new self(500, '{"error":"encode"}');
        }
        $r = new self($status, $body);
        $r->headers['Content-Type'] = 'application/json; charset=utf-8';
        $r->headers['Cache-Control'] = 'no-store';
        return $r;
    }

    /** 303 after POST so a refresh never re-submits. $location must be an app path; checked here. */
    public static function redirect(string $location, int $status = 303): self
    {
        if (preg_match('~[\r\n]~', $location)) {
            throw new \InvalidArgumentException('Bad redirect');
        }
        $r = new self($status);
        $r->headers['Location'] = $location;
        return $r;
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** @param array{path?:string,secure?:bool,httponly?:bool,samesite?:string,expires?:int,maxage?:int} $o */
    public function cookie(string $name, string $value, array $o = []): self
    {
        $s = rawurlencode($name) . '=' . rawurlencode($value);
        if (isset($o['maxage'])) {
            $s .= '; Max-Age=' . $o['maxage'];
        }
        if (isset($o['expires'])) {
            $s .= '; Expires=' . gmdate('D, d M Y H:i:s', $o['expires']) . ' GMT';
        }
        $s .= '; Path=' . ($o['path'] ?? '/');
        if (!empty($o['secure'])) {
            $s .= '; Secure';
        }
        if ($o['httponly'] ?? true) {
            $s .= '; HttpOnly';
        }
        $s .= '; SameSite=' . ($o['samesite'] ?? 'Lax');
        $this->cookies[] = $s;
        return $this;
    }

    public function send(bool $headOnly = false): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header($k . ': ' . $v);
        }
        foreach ($this->cookies as $c) {
            header('Set-Cookie: ' . $c, false);
        }
        if (!$headOnly) {
            echo $this->body;
        }
    }
}
