<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * Login, logout, current user, password change.
 * - One uniform failure result: wrong user, wrong password and locked account look identical to the caller.
 * - Lockout: N failures within the lock window for a username (real or not) or a locked_until on the account.
 * - password_verify() always runs, even for unknown users, so timing does not reveal which usernames exist.
 */
final class Auth
{
    public const OK = 'ok';
    public const FAILED = 'failed';

    private ?string $dummy = null;

    public function __construct(private Db $db, private Session $session, private Csrf $csrf, private Audit $audit, private Config $config, private Settings $settings)
    {
    }

    public static function hash(string $password): string
    {
        return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
    }

    /** @return array<string,mixed>|null the clinic row this installation serves */
    public function clinic(): ?array
    {
        return $this->db->one("SELECT id, slug, name, timezone, locale, currency FROM clinics WHERE slug = ? AND status = 'active'", [(string)$this->config->get('clinic_slug', 'main')]);
    }

    /** @return array{0:string,1:?array<string,mixed>} [OK|FAILED, user] */
    public function attempt(string $username, string $password, string $ip): array
    {
        $clinic = $this->clinic();
        if ($clinic === null) {
            password_verify($password, $this->dummyHash());
            return [self::FAILED, null];
        }
        $cid = (int)$clinic['id'];
        $username = strtolower($username);
        $max = (int)$this->config->get('login.max_failures', 5);
        $lockSec = (int)$this->config->get('login.lock_minutes', 15) * 60;
        $user = $this->db->one('SELECT id, clinic_id, password_hash, active, locked_until, failed_count FROM users WHERE clinic_id = ? AND username = ? AND deleted_at IS NULL', [$cid, $username]);

        $recent = (int)$this->db->value('SELECT COUNT(*) FROM login_attempts WHERE clinic_id = ? AND username = ? AND success = 0 AND created_at > ?', [$cid, $username, Clock::offset(-$lockSec)]);
        $locked = $recent >= $max || ($user !== null && $user['locked_until'] !== null && (string)$user['locked_until'] > Clock::ts());

        $hash = $user !== null ? (string)$user['password_hash'] : $this->dummyHash();
        $passOk = password_verify($password, $hash);
        $ok = $user !== null && (int)$user['active'] === 1 && $passOk && !$locked;

        $this->db->insert('login_attempts', ['clinic_id' => $cid, 'username' => str_cut($username, 64), 'ip' => substr($ip, 0, 45), 'success' => $ok ? 1 : 0, 'created_at' => Clock::ts()]);
        if (random_int(1, 100) === 1) {
            $this->db->run('DELETE FROM login_attempts WHERE created_at < ?', [Clock::offset(-30 * 86400)]);
        }

        if (!$ok) {
            if ($user !== null && !$locked) {
                $expired = $user['locked_until'] !== null && (string)$user['locked_until'] <= Clock::ts();
                $n = ($expired ? 0 : (int)$user['failed_count']) + 1;
                $set = ['failed_count' => $n];
                if ($n >= $max) {
                    $set['locked_until'] = Clock::offset($lockSec);
                }
                $this->db->update('users', $set, ['clinic_id' => $cid, 'id' => (int)$user['id']]);
            }
            $this->audit->log($cid, $user !== null ? (int)$user['id'] : null, $locked ? 'login.locked' : 'login.failed', 'user', $user !== null ? (int)$user['id'] : null, ['username' => str_cut($username, 64)], $ip);
            return [self::FAILED, null];
        }
        if (password_needs_rehash((string)$user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
            $this->db->update('users', ['password_hash' => self::hash($password)], ['clinic_id' => $cid, 'id' => (int)$user['id']]);
        }
        return [self::OK, $user];
    }

    /** Called after a successful attempt(): new session id, new CSRF token, counters reset. */
    public function login(array $user, string $ip): void
    {
        $cid = (int)$user['clinic_id'];
        $uid = (int)$user['id'];
        $this->session->regenerate();
        $this->csrf->rotate();
        $row = $this->db->one('SELECT password_changed_at, must_change_password FROM users WHERE clinic_id = ? AND id = ?', [$cid, $uid]);
        $this->session->set('uid', $uid);
        $this->session->set('cid', $cid);
        $this->session->set('pwd_at', (string)$row['password_changed_at']);
        $this->session->set('_created', Clock::now()->getTimestamp());
        $this->db->update('users', ['failed_count' => 0, 'locked_until' => null, 'last_login_at' => Clock::ts()], ['clinic_id' => $cid, 'id' => $uid]);
        $this->audit->log($cid, $uid, 'login.ok', 'user', $uid, [], $ip);
    }

    public function logout(string $ip): void
    {
        $uid = $this->session->get('uid');
        $cid = $this->session->get('cid');
        if ($uid !== null && $cid !== null) {
            $this->audit->log((int)$cid, (int)$uid, 'logout', 'user', (int)$uid, [], $ip);
        }
        $this->session->destroy();
    }

    /**
     * The logged-in user for this request, or null. Re-checked against the database on every request, so a disabled
     * account, a deleted account or a changed password ends the session immediately.
     * @return array<string,mixed>|null
     */
    public function user(): ?array
    {
        $uid = $this->session->get('uid');
        $cid = $this->session->get('cid');
        if (!is_int($uid) || !is_int($cid)) {
            return null;
        }
        $u = $this->db->one('SELECT id, clinic_id, username, display_name, active, must_change_password, password_changed_at FROM users WHERE clinic_id = ? AND id = ? AND deleted_at IS NULL', [$cid, $uid]);
        if ($u === null || (int)$u['active'] !== 1 || (string)$u['password_changed_at'] !== (string)$this->session->get('pwd_at')) {
            return null;
        }
        $idle = (int)$this->settings->get($cid, 'session_idle_minutes', (string)$this->config->get('session.idle_minutes', 30));
        $abs = (int)$this->settings->get($cid, 'session_absolute_hours', (string)$this->config->get('session.absolute_hours', 12));
        // A clinic can only tighten the config ceilings, never loosen them.
        $idle = min($idle, (int)$this->config->get('session.idle_minutes', 30));
        $abs = min($abs, (int)$this->config->get('session.absolute_hours', 12));
        if (!$this->session->enforce(max(1, $idle), max(1, $abs))) {
            return null;
        }
        return $u;
    }

    /** @return string|null Arabic error, or null on success */
    public function changePassword(array $user, string $current, string $new, string $ip): ?string
    {
        $cid = (int)$user['clinic_id'];
        $uid = (int)$user['id'];
        $row = $this->db->one('SELECT password_hash, username FROM users WHERE clinic_id = ? AND id = ?', [$cid, $uid]);
        if ($row === null || !password_verify($current, (string)$row['password_hash'])) {
            $this->audit->log($cid, $uid, 'password.change_failed', 'user', $uid, [], $ip);
            return 'كلمة المرور الحالية غير صحيحة.';
        }
        if (strtolower($new) === strtolower((string)$row['username']) || hash_equals($current, $new)) {
            return 'كلمة المرور الجديدة لازم تختلف عن الحالية وعن اسم المستخدم.';
        }
        $ts = Clock::ts();
        $this->db->update('users', ['password_hash' => self::hash($new), 'password_changed_at' => $ts, 'must_change_password' => 0, 'updated_at' => $ts], ['clinic_id' => $cid, 'id' => $uid]);
        $this->session->regenerate();
        $this->csrf->rotate();
        $this->session->set('pwd_at', $ts);
        $this->audit->log($cid, $uid, 'password.changed', 'user', $uid, [], $ip);
        return null;
    }

    private function dummyHash(): string
    {
        return $this->dummy ??= self::hash(bin2hex(random_bytes(8)));
    }
}
