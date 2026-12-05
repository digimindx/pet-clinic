<?php
declare(strict_types=1);

use Clinic\Core\Kernel;
use Clinic\Core\Request;
use Clinic\Core\Response;

/** A tiny browser: keeps cookies between requests and talks to the Kernel directly (no web server needed). */
final class TestClient
{
    /** @var array<string,string> */
    public array $cookies = [];
    public ?Response $last = null;
    private Kernel $kernel;

    public function __construct(?Kernel $kernel = null, public string $base = '', public array $server = [])
    {
        $this->kernel = $kernel ?? TestEnv::kernel();
    }

    /** @param array<string,mixed> $post @param array<string,string> $headers */
    public function request(string $method, string $path, array $post = [], array $headers = []): Response
    {
        $server = $this->server + ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_HOST' => 'clinic.test'];
        foreach ($headers as $k => $v) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $query = [];
        if (str_contains($path, '?')) {
            [$path, $qs] = explode('?', $path, 2);
            parse_str($qs, $query);
        }
        try {
            $res = $this->kernel->handle(Request::make($method, $path, $this->base, $query, $post, $this->cookies, $server));
        } catch (\Clinic\Core\HttpException $e) {
            $res = new Response($e->status); // malformed path: App::run turns this into an error page too
        }
        foreach ($res->cookies as $c) {
            [$pair] = explode(';', $c, 2);
            [$k, $v] = array_map('rawurldecode', explode('=', $pair, 2));
            if ($v === '' || str_contains($c, 'Max-Age=0')) {
                unset($this->cookies[$k]);
            } else {
                $this->cookies[$k] = $v;
            }
        }
        return $this->last = $res;
    }

    public function get(string $path, array $headers = []): Response
    {
        return $this->request('GET', $path, [], $headers);
    }

    public function post(string $path, array $post = [], array $headers = []): Response
    {
        return $this->request('POST', $path, $post, $headers);
    }

    /** CSRF token from the last HTML page (or from a fresh GET of $from). */
    public function token(?string $from = null): string
    {
        $body = $from !== null ? $this->get($from)->body : ($this->last?->body ?? '');
        if (!preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $body, $m)) {
            throw new AssertionFailed('no CSRF token on page');
        }
        return $m[1];
    }

    /** Full login through the real form. Returns the response of the POST. */
    public function login(string $user, string $pass): Response
    {
        $t = $this->token('/login');
        return $this->post('/login', ['_csrf' => $t, 'username' => $user, 'password' => $pass]);
    }

    public function sid(): string
    {
        return $this->cookies['clinic_sid'] ?? $this->cookies['__Host-clinic_sid'] ?? '';
    }
}
