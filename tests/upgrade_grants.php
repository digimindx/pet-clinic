<?php
declare(strict_types=1);

/**
 * Proves that an upgrade run with admin credentials leaves the app user able to use what it created.
 *
 * Why it exists: public/install.php grants the app user DML per table, so a table created later by
 * bin/upgrade.php has no grant at all and every page that touches it answers 500. This script rebuilds that exact
 * situation: a database at the pre-upgrade schema, an app user limited to the tables that existed then, and then
 * bin/upgrade.php run as an admin. At the end it connects AS THE APP USER and writes to the new table.
 *
 * Usage (same credentials as tests/run.php, which must be allowed to create databases and users):
 *
 *   CLINIC_TEST_DRIVER=mysql CLINIC_TEST_HOST=127.0.0.1 CLINIC_TEST_PORT=3307 \
 *   CLINIC_TEST_USER=root CLINIC_TEST_PASS= php tests/upgrade_grants.php
 *
 * SQLite is skipped: the file is the database and there are no grants to prove.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
$root = dirname(__DIR__);
require $root . '/src/autoload.php';

$driver = getenv('CLINIC_TEST_DRIVER') ?: 'sqlite';
if ($driver === 'sqlite') {
    fwrite(STDOUT, "sqlite: nothing to prove, the database file is the only permission.\n");
    exit(0);
}
$host = getenv('CLINIC_TEST_HOST') ?: '127.0.0.1';
$port = (int)(getenv('CLINIC_TEST_PORT') ?: ($driver === 'mysql' ? 3306 : 5432));
$adminUser = (string)getenv('CLINIC_TEST_USER');
$adminPass = (string)getenv('CLINIC_TEST_PASS');

$dbName = 'clinic_grant_' . bin2hex(random_bytes(4));
$appUser = 'clinic_grant_app';
$appPass = 'Grant-Pass-' . bin2hex(random_bytes(6));

$fail = static function (string $msg): void {
    fwrite(STDERR, "FAIL  $msg\n");
    exit(1);
};

$adminDsn = $driver === 'mysql'
    ? "mysql:host=$host;port=$port;dbname=mysql;charset=utf8mb4"
    : "pgsql:host=$host;port=$port;dbname=postgres";
$appDsn = $driver === 'mysql'
    ? "mysql:host=$host;port=$port;dbname=$dbName;charset=utf8mb4"
    : "pgsql:host=$host;port=$port;dbname=$dbName";
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

$tmp = sys_get_temp_dir() . '/clinic-grant-' . bin2hex(random_bytes(4));
$cleanup = static function () use ($driver, $adminDsn, $adminUser, $adminPass, $dbName, $appUser, $tmp, $opts): void {
    try {
        $a = new PDO($adminDsn, $adminUser, $adminPass, $opts);
        if ($driver === 'mysql') {
            $a->exec("DROP DATABASE IF EXISTS `$dbName`");
            $a->exec("DROP USER IF EXISTS '$appUser'@'localhost', '$appUser'@'127.0.0.1'");
        } else {
            $a->exec("DROP DATABASE IF EXISTS \"$dbName\"");
            $a->exec("DROP ROLE IF EXISTS \"$appUser\"");
        }
    } catch (Throwable $e) {
        // cleanup is best effort
    }
    if (is_dir($tmp)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($tmp);
    }
};

try {
    $admin = new PDO($adminDsn, $adminUser, $adminPass, $opts);
    if ($driver === 'mysql') {
        $admin->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    } else {
        $admin->exec("CREATE DATABASE \"$dbName\" ENCODING 'UTF8' TEMPLATE template0");
    }
    $db = new PDO($appDsn, $adminUser, $adminPass, $opts);

    // 1. the schema as the app shipped it before this upgrade
    $db->exec((string)file_get_contents("$root/migrations/0001_initial.$driver.sql"));
    $db->exec((string)file_get_contents("$root/migrations/0001_seed.sql"));
    if ($driver === 'mysql') {
        $db->exec('ALTER TABLE owners DROP COLUMN status');
        $db->exec('DROP TABLE vaccination_followups');
    } else {
        $db->exec('ALTER TABLE owners DROP COLUMN status');
        $db->exec('DROP TABLE vaccination_followups');
    }
    $db->exec("DELETE FROM role_permissions WHERE role_id IN (SELECT id FROM roles WHERE code = 'manager')");
    $db->exec("DELETE FROM roles WHERE code = 'manager'");

    // a client and an animal, so the app user has something to point a follow-up row at
    $cid = (int)$db->query("SELECT id FROM clinics WHERE slug = 'main'")->fetchColumn();
    $db->exec("INSERT INTO owners (clinic_id, full_name, phone_mobile, registered_on) VALUES ($cid, 'عميل للاختبار', '01000000000', '2026-01-01')");
    $ownerId = (int)$db->lastInsertId();
    $speciesId = (int)$db->query("SELECT id FROM species WHERE clinic_id = $cid ORDER BY id LIMIT 1")->fetchColumn();
    $db->exec("INSERT INTO patients (clinic_id, owner_id, name, species_id, sex) VALUES ($cid, $ownerId, 'حيوان للاختبار', $speciesId, 'female')");
    $patientId = (int)$db->lastInsertId();
    $db->exec("INSERT INTO users (clinic_id, username, display_name, password_hash, password_changed_at) VALUES ($cid, 'grant_vet', 'طبيب الاختبار', 'x', '2026-01-01 00:00:00')");
    $vetId = (int)$db->lastInsertId();

    // 2. the app user exactly as the installer leaves it: DML on the tables that exist now, nothing else
    $tables = [];
    if ($driver === 'mysql') {
        $st = $db->prepare('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = ?');
        $st->execute([$dbName]);
        $tables = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        foreach (['localhost', '127.0.0.1'] as $h) {
            $admin->exec("CREATE USER '$appUser'@'$h' IDENTIFIED BY " . $admin->quote($appPass));
            foreach ($tables as $t) {
                $admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `$dbName`.`$t` TO '$appUser'@'$h'");
            }
        }
    } else {
        $st = $db->query("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'");
        $tables = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
        $admin->exec("CREATE ROLE \"$appUser\" LOGIN PASSWORD " . $admin->quote($appPass));
        $admin->exec("GRANT CONNECT ON DATABASE \"$dbName\" TO \"$appUser\"");
        $db->exec("GRANT USAGE ON SCHEMA public TO \"$appUser\"");
        foreach ($tables as $t) {
            $db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON \"$t\" TO \"$appUser\"");
        }
        $db->exec("GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO \"$appUser\"");
    }
    echo 'tables before the upgrade: ' . count($tables) . ", app user: $appUser\n";

    // 3. a copy of the app whose config uses the app user, then the upgrade as an admin
    foreach (['bin', 'src', 'config'] as $dir) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $f) {
            $target = $tmp . '/' . substr($f->getPathname(), strlen($root) + 1);
            if ($f->isDir()) {
                @mkdir($target, 0777, true);
            } else {
                @mkdir(dirname($target), 0777, true);
                copy($f->getPathname(), $target);
            }
        }
    }
    file_put_contents($tmp . '/config/database.php', "<?php\nreturn ['driver' => '$driver', 'host' => '$host', 'port' => $port, "
        . "'name' => '$dbName', 'user' => '$appUser', 'password' => " . var_export($appPass, true) . "];\n");

    $cmd = escapeshellarg(PHP_BINARY) . ' bin/upgrade.php';
    $env = [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'CLINIC_ADMIN_USER' => $adminUser,
        'CLINIC_ADMIN_PASS' => $adminPass,
        'CLINIC_ADMIN_HOST' => $host,
        'CLINIC_ADMIN_PORT' => (string)$port,
    ];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    echo $out;
    if ($code !== 0) {
        $fail("bin/upgrade.php exited $code");
    }
    if (!str_contains($out, 'grants for ' . $appUser)) {
        $fail('the upgrade did not report granting the app user on the new table');
    }

    // 4. the real question: can the app user use the table the upgrade created?
    $app = new PDO($appDsn, $appUser, $appPass, $opts);
    $ts = gmdate('Y-m-d H:i:s');
    $ins = $app->prepare('INSERT INTO vaccination_followups (clinic_id, patient_id, vaccine_name, due_on, contacted_by, contacted_at, outcome, note, created_at, updated_at)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->execute([$cid, $patientId, 'التطعيم الرباعي', gmdate('Y-m-d'), $vetId, $ts, 'booked', 'من اختبار الصلاحيات', $ts, $ts]);
    $rows = (int)$app->query('SELECT COUNT(*) FROM vaccination_followups')->fetchColumn();
    if ($rows !== 1) {
        $fail('the app user could not read back its own row');
    }
    echo "PASS  the app user inserts into vaccination_followups and reads it back\n";

    $app->exec("UPDATE owners SET status = 'inactive' WHERE id = $ownerId");
    $status = (string)$app->query("SELECT status FROM owners WHERE id = $ownerId")->fetchColumn();
    if ($status !== 'inactive') {
        $fail('the app user could not update the new owners.status column');
    }
    echo "PASS  the app user updates owners.status (the column the upgrade added)\n";

    // 5. and it cannot change the schema, so the grant did not widen anything
    try {
        $app->exec('CREATE TABLE should_not_exist (id INT)');
        $fail('the app user was able to create a table');
    } catch (PDOException $e) {
        echo "PASS  the app user still cannot create tables\n";
    }

    $cleanup();
    echo "\nall checks passed on $driver\n";
    exit(0);
} catch (Throwable $e) {
    $cleanup();
    fwrite(STDERR, 'FAIL  ' . $e->getMessage() . "\n");
    exit(1);
}
