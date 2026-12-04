<?php
declare(strict_types=1);

/**
 * Create a user (or reset a password) from the command line, e.g. when you are locked out.
 *   CLINIC_PASS='long password here' php bin/create-user.php --username=dr.sara --name="د. سارة" --role=veterinarian [--must-change] [--reset]
 * --reset: set a new password on an existing user (also clears the lockout). Roles: admin, veterinarian, receptionist, cashier, readonly.
 * The password is read from the CLINIC_PASS environment variable, never from the command line.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
$root = dirname(__DIR__);
require $root . '/src/autoload.php';

use Clinic\Core\Auth;
use Clinic\Core\Clock;
use Clinic\Core\Config;
use Clinic\Core\Db;

$o = getopt('', ['username:', 'name:', 'role:', 'must-change', 'reset']);
$pass = (string)getenv('CLINIC_PASS');
$username = strtolower((string)($o['username'] ?? ''));
if (!preg_match('/^[a-z0-9._-]{3,64}$/', $username) || strlen($pass) < 12) {
    fwrite(STDERR, "Need --username (3-64: a-z 0-9 . _ -) and CLINIC_PASS of at least 12 characters.\n");
    exit(1);
}
$cfg = Config::load($root);
$db = Db::connect((array)($cfg->get('database') ?? throw new RuntimeException('config/database.php missing: run install.php first')));
$cid = (int)$db->value('SELECT id FROM clinics WHERE slug = ?', [(string)$cfg->get('clinic_slug', 'main')]);
$now = Clock::ts();
if (isset($o['reset'])) {
    $n = $db->update('users', ['password_hash' => Auth::hash($pass), 'password_changed_at' => $now, 'updated_at' => $now, 'failed_count' => 0, 'locked_until' => null, 'must_change_password' => isset($o['must-change']) ? 1 : 0], ['clinic_id' => $cid, 'username' => $username]);
    echo $n === 1 ? "Password reset for $username\n" : "No such user\n";
    exit($n === 1 ? 0 : 1);
}
$role = (string)($o['role'] ?? '');
$rid = $db->value('SELECT id FROM roles WHERE clinic_id = ? AND code = ?', [$cid, $role]);
if ($rid === null || trim((string)($o['name'] ?? '')) === '') {
    fwrite(STDERR, "Need --name and a valid --role.\n");
    exit(1);
}
$db->transaction(function (Db $d) use ($cid, $username, $o, $pass, $rid) {
    $uid = $d->insert('users', ['clinic_id' => $cid, 'username' => $username, 'display_name' => trim((string)$o['name']), 'password_hash' => Auth::hash($pass), 'must_change_password' => isset($o['must-change']) ? 1 : 0]);
    $d->insert('user_roles', ['clinic_id' => $cid, 'user_id' => $uid, 'role_id' => (int)$rid]);
});
echo "Created $username\n";
