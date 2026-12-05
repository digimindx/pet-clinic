<?php
declare(strict_types=1);

use Clinic\Core\App;
use Clinic\Core\Auth;
use Clinic\Core\Clock;
use Clinic\Core\Config;
use Clinic\Core\Db;
use Clinic\Core\Logger;

/** Builds a throwaway database (sqlite file, or a new MySQL/PostgreSQL database) and a kernel on top of it. */
final class TestEnv
{
    public static string $root;
    public static string $storage;
    public static Db $db;
    public static Config $config;
    public static Logger $logger;
    private static ?array $admin = null;   // [driver, name] of a created server database, dropped at cleanup
    private static string $sqliteFile = '';

    public static function boot(): void
    {
        if (isset(self::$db)) {
            return;
        }
        self::$root = dirname(__DIR__);
        self::$storage = sys_get_temp_dir() . '/clinic-test-' . bin2hex(random_bytes(4));
        mkdir(self::$storage . '/logs', 0700, true);
        $driver = getenv('CLINIC_TEST_DRIVER') ?: 'sqlite';
        $name = 'clinic_test_' . bin2hex(random_bytes(4));
        if ($driver === 'sqlite') {
            self::$sqliteFile = self::$storage . '/test.sqlite';
            $cfg = ['driver' => 'sqlite', 'path' => self::$sqliteFile];
        } else {
            $h = getenv('CLINIC_TEST_HOST') ?: '127.0.0.1';
            $p = (int)(getenv('CLINIC_TEST_PORT') ?: ($driver === 'mysql' ? 3306 : 5432));
            $u = (string)getenv('CLINIC_TEST_USER');
            $pw = (string)getenv('CLINIC_TEST_PASS');
            $admin = Db::connect(['driver' => $driver, 'host' => $h, 'port' => $p, 'name' => $driver === 'mysql' ? 'mysql' : 'postgres', 'user' => $u, 'password' => $pw]);
            $admin->pdo()->exec($driver === 'mysql' ? "CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" : "CREATE DATABASE \"$name\" ENCODING 'UTF8' TEMPLATE template0");
            self::$admin = [$admin, $name, $driver];
            $cfg = ['driver' => $driver, 'host' => $h, 'port' => $p, 'name' => $name, 'user' => $u, 'password' => $pw];
        }
        self::$db = Db::connect($cfg);
        self::loadSql(self::$root . '/migrations/0001_initial.' . $driver . '.sql');
        self::loadSql(self::$root . '/migrations/0001_seed.sql');
        self::$config = Config::load(self::$root, ['storage_dir' => self::$storage, 'database' => $cfg, 'login' => ['ip_limit' => 1000]]);
        self::$logger = new Logger(self::$storage . '/logs');
        $clinicId = (int)self::$db->value("SELECT id FROM clinics WHERE slug = 'main'");
        self::$db->update('clinics', ['name' => 'عيادة الأمل'], ['id' => $clinicId]);
        self::user('admin1', 'admin', 'د. أحمد مبروك', 'Admin-pass-12345');
        self::user('recep1', 'receptionist', 'منى سعيد', 'Recep-pass-12345');
        self::user('ro1', 'readonly', 'مراجع', 'Readonly-pass-123');
        self::user('vet1', 'veterinarian', 'د. أحمد مبروك', 'Vet-pass-12345');
    }

    /** Reset everything that could leak between tests: clock, rate-limit files, sessions, lockouts, extra users. */
    public static function fresh(): void
    {
        self::boot();
        Clock::set(null);
        foreach (['ratelimit', 'sessions'] as $d) {
            foreach (glob(self::$storage . '/' . $d . '/*') ?: [] as $f) {
                @unlink($f);
            }
        }
        self::$db->run('DELETE FROM login_attempts');
        self::$db->run("UPDATE users SET failed_count = 0, locked_until = NULL, active = 1, must_change_password = 0, deleted_at = NULL");
        foreach (['admin1' => 'Admin-pass-12345', 'recep1' => 'Recep-pass-12345', 'ro1' => 'Readonly-pass-123'] as $u => $pw) {
            self::$db->update('users', ['password_hash' => Auth::hash($pw), 'password_changed_at' => '2026-01-01 00:00:00', 'display_name' => $u === 'admin1' ? 'د. أحمد مبروك' : ($u === 'recep1' ? 'منى سعيد' : 'مراجع')], ['username' => $u]);
        }
    }

    public static function user(string $username, string $role, string $display, string $password): int
    {
        $cid = (int)self::$db->value("SELECT id FROM clinics WHERE slug = 'main'");
        $id = self::$db->insert('users', ['clinic_id' => $cid, 'username' => $username, 'display_name' => $display, 'password_hash' => Auth::hash($password), 'password_changed_at' => '2026-01-01 00:00:00']);
        $rid = (int)self::$db->value('SELECT id FROM roles WHERE clinic_id = ? AND code = ?', [$cid, $role]);
        self::$db->insert('user_roles', ['clinic_id' => $cid, 'user_id' => $id, 'role_id' => $rid]);
        return $id;
    }

    public static function kernel(?Config $config = null): \Clinic\Core\Kernel
    {
        return App::kernel($config ?? self::$config, self::$logger, self::$db);
    }

    public static function loadSql(string $file): void
    {
        $lines = [];
        foreach (preg_split('/\r\n|\n|\r/', (string)file_get_contents($file)) as $l) {
            if (!str_starts_with(ltrim($l), '--')) {
                $lines[] = $l;
            }
        }
        foreach (preg_split('/;\s*\n/', implode("\n", $lines)) as $stmt) {
            if (trim($stmt) !== '') {
                self::$db->pdo()->exec($stmt);
            }
        }
    }

    public static function cleanup(): void
    {
        if (!isset(self::$db)) {
            return;
        }
        if (self::$admin !== null) {
            [$admin, $name, $driver] = self::$admin;
            self::$db = Db::connect(['driver' => 'sqlite', 'path' => ':memory:']); // drop our connection first
            try {
                $admin->pdo()->exec($driver === 'mysql' ? "DROP DATABASE `$name`" : "DROP DATABASE \"$name\" WITH (FORCE)");
            } catch (Throwable $e) {
                fwrite(STDOUT, 'note: could not drop ' . $name . ': ' . $e->getMessage() . "\n");
            }
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$storage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir(self::$storage);
    }
}
