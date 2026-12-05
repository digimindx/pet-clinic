<?php
declare(strict_types=1);

namespace Clinic\Core;

/** Synchronizer token per session, compared in constant time. Same-origin headers are checked as a second layer. */
final class Csrf
{
    public const FIELD = '_csrf';

    public function __construct(private Session $session)
    {
    }

    public function token(): string
    {
        $t = $this->session->get('_csrf');
        if (!is_string($t) || strlen($t) !== 64) {
            $t = bin2hex(random_bytes(32));
            $this->session->set('_csrf', $t);
        }
        return $t;
    }

    /** New token (after login/logout) so a token seen before authentication is useless afterwards. */
    public function rotate(): void
    {
        $this->session->forget('_csrf');
    }

    public function valid(Request $req): bool
    {
        $given = $req->post[self::FIELD] ?? $req->header('X-CSRF-Token') ?? '';
        $known = $this->session->get('_csrf');
        if (!is_string($given) || !is_string($known) || $known === '' || !hash_equals($known, $given)) {
            return false;
        }
        return $this->sameOrigin($req);
    }

    /** Origin / Sec-Fetch-Site must not say "cross-site". Missing headers are allowed (old clients); the token still has to match. */
    public function sameOrigin(Request $req): bool
    {
        $site = $req->header('Sec-Fetch-Site');
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
            return false;
        }
        $origin = $req->header('Origin');
        if ($origin !== null && $origin !== 'null') {
            $h = parse_url($origin);
            $oh = strtolower((string)($h['host'] ?? '')) . (isset($h['port']) ? ':' . $h['port'] : '');
            if ($oh !== $req->host()) {
                return false;
            }
        } elseif ($origin === 'null') {
            return false;
        }
        return true;
    }
}
