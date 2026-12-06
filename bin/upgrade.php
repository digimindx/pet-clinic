<?php
declare(strict_types=1);

/**
 * Upgrade an existing installation to this version. Safe to run more than once: every step checks first.
 *   php bin/upgrade.php
 *
 * 0002: owners.status ('active' | 'inactive'). Clients are never deleted, they are marked inactive.
 * 0003: the manager role (مدير), one level below the clinic owner, with the operational permissions only.
 * 0004: the vaccination_followups table (سجل التواصل في متابعة التطعيمات).
 * 0005: users.theme (فاتح/غامق/تلقائي لكل مستخدم) and notification_reads (اللي اتقرأ في جرس التنبيهات).
 *
 * It never touches config/, storage/ or your data: it only adds what is missing.
 * New installations get everything from public/install.php and do not need this.
 *
 * WHY IT NEEDS AN ADMIN ACCOUNT
 * public/install.php creates the app user (clinic_app) with per-table DML only: SELECT/INSERT/UPDATE/DELETE.
 * It cannot ALTER or CREATE, by design. So this script takes a separate account for the schema changes from the
 * environment, and never asks you to edit config/database.php:
 *
 *   CLINIC_ADMIN_USER   user allowed to change the schema (default: the app user from config)
 *   CLINIC_ADMIN_PASS   its password (empty is allowed, e.g. XAMPP root)
 *   CLINIC_ADMIN_HOST   optional, when that account lives on another host
 *   CLINIC_ADMIN_PORT   optional, when it listens on another port
 *
 *   Windows cmd:        set CLINIC_ADMIN_USER=root & set CLINIC_ADMIN_PASS=secret & php bin\upgrade.php
 *   PowerShell:         $env:CLINIC_ADMIN_USER="root"; $env:CLINIC_ADMIN_PASS="secret"; php bin/upgrade.php
 *   Linux / macOS:      CLINIC_ADMIN_USER=root CLINIC_ADMIN_PASS='secret' php bin/upgrade.php
 *
 * Data changes (the manager role and its permissions) still go through the app credentials. When the app
 * credentials are refused for a schema change, the script stops and prints the exact GRANT to run instead of a
 * stack trace. SQLite needs none of this: the file is the database.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
$root = dirname(__DIR__);
require $root . '/src/autoload.php';

use Clinic\Core\Config;
use Clinic\Core\Db;

$cfg = Config::load($root);
$dbConf = (array)($cfg->get('database') ?? []);
if ($dbConf === []) {
    fwrite(STDERR, "config/database.php missing: run public/install.php first.\n");
    exit(1);
}
$driver = (string)($dbConf['driver'] ?? 'sqlite');
$dbName = (string)($dbConf['name'] ?? '');
$appUser = (string)($dbConf['user'] ?? '');

$envVal = static function (string $key): ?string {
    $v = getenv($key);
    return ($v === false || trim($v) === '') ? null : trim($v);
};
$adminUser = $envVal('CLINIC_ADMIN_USER');

try {
    $db = Db::connect($dbConf);
} catch (Throwable $e) {
    fwrite(STDERR, "تعذر الاتصال بقاعدة البيانات بالحساب اللي في config/database.php: " . $e->getMessage() . "\n");
    exit(1);
}
$pdo = $db->pdo();        // checks and data changes (DML): the app credentials are enough

// Schema changes go through this connection: the admin account when one is given, else the app account.
$ddlPdo = $pdo;
if ($adminUser !== null) {
    $ddlConf = $dbConf;
    $ddlConf['user'] = $adminUser;
    $ddlConf['password'] = (string)($envVal('CLINIC_ADMIN_PASS') ?? '');
    if (($h = $envVal('CLINIC_ADMIN_HOST')) !== null) {
        $ddlConf['host'] = $h;
    }
    if (($p = $envVal('CLINIC_ADMIN_PORT')) !== null) {
        $ddlConf['port'] = (int)$p;
    }
    try {
        $ddlPdo = Db::connect($ddlConf)->pdo();
    } catch (Throwable $e) {
        fwrite(STDERR, "تعذر الاتصال بحساب الإدارة '$adminUser': " . $e->getMessage() . "\n");
        exit(1);
    }
}

/** A permission failure on ALTER/CREATE, as opposed to a broken statement. */
function upgrade_permission_error(Throwable $e): bool
{
    $state = (string)$e->getCode();
    if (in_array($state, ['42000', '42501'], true)) {
        return true;
    }
    return preg_match('/(access denied|command denied|insufficient privilege|permission denied|must be owner|not owner|no privileges)/i', $e->getMessage()) === 1;
}

/** Stops with the exact command to run, instead of a stack trace the clinic cannot act on. */
function upgrade_ddl_denied(string $driver, string $dbName, string $appUser, ?string $adminUser): void
{
    $admin = $driver === 'pgsql' ? 'postgres' : 'root';
    $msg = "\n[!] قاعدة البيانات رفضت تعديل الهيكل (ALTER/CREATE): الحساب المستخدم مش معاه صلاحية DDL.\n"
        . "    ده مش عطل في التطبيق: حساب التطبيق بيتعمل بـ DML بس، وده مقصود.\n\n"
        . "    الحل: شغّل الترقية بحساب إداري، من غير ما تلمس config/database.php:\n\n"
        . "      Windows (cmd):\n"
        . "        set CLINIC_ADMIN_USER=$admin\n"
        . "        set CLINIC_ADMIN_PASS=كلمة-مرور-الحساب-الإداري\n"
        . "        php bin\\upgrade.php\n\n"
        . "      Windows (PowerShell):\n"
        . "        \$env:CLINIC_ADMIN_USER=\"root\"; \$env:CLINIC_ADMIN_PASS=\"كلمة-مرور-الحساب-الإداري\"; php bin/upgrade.php\n\n"
        . "      Linux / macOS:\n"
        . "        CLINIC_ADMIN_USER=$admin CLINIC_ADMIN_PASS='كلمة-مرور-الحساب-الإداري' php bin/upgrade.php\n\n";
    if ($driver === 'mysql') {
        $msg .= "    أو بدّل ده: ادّي حساب التطبيق صلاحية مؤقتة ثم اشيلها بعد الترقية:\n\n"
            . "      mysql -u root -p -e \"GRANT ALTER, CREATE, INDEX, REFERENCES ON `{$dbName}`.* TO '{$appUser}'@'localhost', '{$appUser}'@'127.0.0.1';\"\n"
            . "      php bin/upgrade.php\n"
            . "      mysql -u root -p -e \"REVOKE ALTER, CREATE, INDEX, REFERENCES ON `{$dbName}`.* FROM '{$appUser}'@'localhost', '{$appUser}'@'127.0.0.1';\"\n\n"
            . "    (المثبت بيعمل الحساب على localhost و127.0.0.1 الاتنين، فالاثنين في نفس الأمر. لو واحد منهم مش موجود،\n"
            . "     شيله من الأمر أو استخدم مسار CLINIC_ADMIN_USER اللي فوق.)\n";
    } elseif ($driver === 'pgsql') {
        $msg .= "    أو بدّل ده: خلي حساب التطبيق قادر على إنشاء جداول في الـ schema، أو نفّذ الترقية بحساب مالك القاعدة:\n\n"
            . "      GRANT CREATE ON SCHEMA public TO {$appUser};\n"
            . "      -- ولو الجداول مملوكة لحساب تاني: ALTER TABLE owners OWNER TO {$appUser};\n\n";
    }
    $msg .= $adminUser === null
        ? "    ملاحظة: مفيش CLINIC_ADMIN_USER متظبط في البيئة، فالسكربت استخدم حساب التطبيق.\n"
        : "    ملاحظة: CLINIC_ADMIN_USER=$adminUser اتظبط بس الحساب ده نفسه مش قادر يعدّل الهيكل.\n";
    fwrite(STDERR, $msg);
    exit(2);
}

/** Runs one schema statement, and turns a permission failure into the message above. */
$runDdl = static function (string $sql) use (&$ddlPdo, $driver, $dbName, $appUser, $adminUser): void {
    try {
        $ddlPdo->exec($sql);
    } catch (Throwable $e) {
        if (!upgrade_permission_error($e)) {
            throw $e;
        }
        upgrade_ddl_denied($driver, $dbName, $appUser, $adminUser);
    }
};

/**
 * A table created by an upgrade has no grant for the app user, because the installer granted per table at install
 * time. So every table this script creates gets the same privileges the installer would have given it, on the same
 * host patterns (localhost and 127.0.0.1 for MySQL). When the app runs as the admin account there is nothing to do.
 */
$grantApp = static function (string $table, string $privileges) use ($driver, $ddlPdo, $appUser, $adminUser, $dbName): void {
    if ($driver === 'sqlite') {
        return;
    }
    if ($appUser === '' || $appUser === $adminUser) {
        echo "grants for $table: skipped (the app uses the same account as this run)\n";
        return;
    }
    try {
        if ($driver === 'mysql') {
            $st = $ddlPdo->prepare('SELECT DISTINCT Host FROM mysql.user WHERE User = ?');
            $st->execute([$appUser]);
            $hosts = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
            if ($hosts === []) {
                echo "! app user '$appUser' is not in mysql.user: grant $privileges on `$dbName`.`$table` yourself\n";
                return;
            }
            $targets = [];
            foreach ($hosts as $h) {
                $targets[] = $ddlPdo->quote($appUser) . '@' . $ddlPdo->quote($h);
            }
            $ddlPdo->exec('GRANT ' . $privileges . ' ON `' . $dbName . '`.`' . $table . '` TO ' . implode(', ', $targets));
            echo "grants for $appUser on $table: $privileges (" . implode(', ', $hosts) . ")\n";
            return;
        }
        $ddlPdo->exec('GRANT ' . $privileges . ' ON "' . $table . '" TO "' . $appUser . '"');
        $ddlPdo->exec('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO "' . $appUser . '"');
        echo "grants for $appUser on $table: $privileges (+ sequence usage)\n";
    } catch (Throwable $e) {
        echo "! grants for $appUser on $table failed: " . $e->getMessage() . "\n"
            . "  the table exists but the app cannot use it until you run, as an admin:\n"
            . "  GRANT $privileges ON `$dbName`.`$table` TO '$appUser'@'localhost', '$appUser'@'127.0.0.1';\n";
    }
};

$column = "status VARCHAR(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive'))";
$index = 'ix_owners_clinic_id_status';

$hasColumn = static function () use ($pdo, $driver): bool {
    if ($driver === 'sqlite') {
        foreach ($pdo->query('PRAGMA table_info(owners)')->fetchAll() as $row) {
            if (strtolower((string)$row['name']) === 'status') {
                return true;
            }
        }
        return false;
    }
    if ($driver === 'mysql') {
        $st = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'owners' AND COLUMN_NAME = 'status'");
        return (int)$st->fetchColumn() > 0;
    }
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'owners' AND column_name = 'status'");
    return (int)$st->fetchColumn() > 0;
};

$hasIndex = static function () use ($pdo, $driver, $index): bool {
    if ($driver === 'sqlite') {
        foreach ($pdo->query("PRAGMA index_list(owners)")->fetchAll() as $row) {
            if ((string)$row['name'] === $index) {
                return true;
            }
        }
        return false;
    }
    if ($driver === 'mysql') {
        $st = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'owners' AND INDEX_NAME = '" . $index . "'");
        return (int)$st->fetchColumn() > 0;
    }
    $st = $pdo->query("SELECT COUNT(*) FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'owners' AND indexname = '" . $index . "'");
    return (int)$st->fetchColumn() > 0;
};

echo "driver: $driver\n";
echo 'schema changes as: ' . ($driver === 'sqlite' ? 'the database file' : ($adminUser !== null ? "$adminUser (CLINIC_ADMIN_USER)" : "$appUser (app credentials)")) . "\n";
$changed = 0;

if ($hasColumn()) {
    echo "owners.status: already there\n";
} else {
    $runDdl('ALTER TABLE owners ADD COLUMN ' . $column);
    echo "owners.status: added (every existing client becomes active)\n";
    $changed++;
}

if ($hasIndex()) {
    echo "$index: already there\n";
} else {
    $runDdl('CREATE INDEX ' . $index . ' ON owners (clinic_id, status)');
    echo "$index: added\n";
    $changed++;
}

// 0003: the manager role, one level below the clinic owner. Operational permissions only:
// no user.manage and no settings.manage, those stay with the owner.
$managerPerms = ['owner.read', 'owner.write', 'patient.read', 'patient.write', 'visit.read', 'visit.read_clinical',
    'visit.write', 'visit.close', 'vaccination.write', 'appointment.read', 'appointment.write', 'invoice.read',
    'invoice.create', 'invoice.void', 'payment.write', 'stock.read', 'stock.manage', 'lookup.manage', 'report.view'];

$slug = (string)$cfg->get('clinic_slug', 'main');
$clinicId = (int)$db->value('SELECT id FROM clinics WHERE slug = ?', [$slug]);
if ($clinicId === 0) {
    fwrite(STDERR, "clinic row not found for slug '$slug'\n");
    exit(1);
}
$roleId = $db->value('SELECT id FROM roles WHERE clinic_id = ? AND code = ?', [$clinicId, 'manager']);
if ($roleId === null) {
    $roleId = $db->insert('roles', ['clinic_id' => $clinicId, 'code' => 'manager', 'name_en' => 'Manager', 'name_ar' => 'مدير']);
    echo "role manager: added (مدير)\n";
    $changed++;
} else {
    echo "role manager: already there\n";
}
$granted = 0;
foreach ($managerPerms as $code) {
    $pid = $db->value('SELECT id FROM permissions WHERE code = ?', [$code]);
    if ($pid === null) {
        echo "permission $code: not in this database, skipped\n";
        continue;
    }
    $has = $db->value('SELECT 1 FROM role_permissions WHERE clinic_id = ? AND role_id = ? AND permission_id = ?', [$clinicId, (int)$roleId, (int)$pid]);
    if ($has === null) {
        $db->insert('role_permissions', ['clinic_id' => $clinicId, 'role_id' => (int)$roleId, 'permission_id' => (int)$pid]);
        $granted++;
    }
}
echo $granted === 0 ? "role manager permissions: already there\n" : "role manager permissions: $granted granted\n";
$changed += $granted;

// 0004: vaccination_followups, the call log behind متابعة التطعيمات. One row per call, never updated.
$hasTable = static function () use ($pdo, $driver): bool {
    if ($driver === 'sqlite') {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'vaccination_followups'")->fetchColumn() !== false;
    }
    if ($driver === 'mysql') {
        $st = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vaccination_followups'");
        return (int)$st->fetchColumn() > 0;
    }
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'vaccination_followups'");
    return (int)$st->fetchColumn() > 0;
};
if ($hasTable()) {
    echo "vaccination_followups: already there\n";
} else {
    $ddl = [
        'sqlite' => [
            "CREATE TABLE vaccination_followups (\n"
            . "  id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
            . "  clinic_id INTEGER NOT NULL,\n"
            . "  patient_id INTEGER NOT NULL,\n"
            . "  vaccination_id INTEGER,\n"
            . "  vaccine_name VARCHAR(150) NOT NULL,\n"
            . "  due_on TEXT NOT NULL CHECK (due_on IS NULL OR COALESCE(date(due_on) = due_on, 0)),\n"
            . "  contacted_by INTEGER NOT NULL,\n"
            . "  contacted_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (contacted_at IS NULL OR COALESCE(datetime(contacted_at) = contacted_at, 0)),\n"
            . "  outcome VARCHAR(20) NOT NULL CHECK (outcome IN ('booked','refused','no_answer')),\n"
            . "  note VARCHAR(500),\n"
            . "  created_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (created_at IS NULL OR COALESCE(datetime(created_at) = created_at, 0)),\n"
            . "  updated_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (updated_at IS NULL OR COALESCE(datetime(updated_at) = updated_at, 0)),\n"
            . "  CONSTRAINT uq_vaccination_followups_tenant UNIQUE (clinic_id, id),\n"
            . "  CONSTRAINT fk_vaccination_followups_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,\n"
            . "  CONSTRAINT fk_vaccination_followups_vaccination_id FOREIGN KEY (clinic_id, vaccination_id) REFERENCES vaccinations (clinic_id, id) ON DELETE RESTRICT,\n"
            . "  CONSTRAINT fk_vaccination_followups_contacted_by FOREIGN KEY (clinic_id, contacted_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT\n"
            . ")",
            'CREATE INDEX ix_vaccination_followups_patient ON vaccination_followups (clinic_id, patient_id)',
        ],
        'mysql' => [
            "CREATE TABLE vaccination_followups (\n"
            . "  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,\n"
            . "  clinic_id BIGINT NOT NULL,\n"
            . "  patient_id BIGINT NOT NULL,\n"
            . "  vaccination_id BIGINT,\n"
            . "  vaccine_name VARCHAR(150) NOT NULL,\n"
            . "  due_on DATE NOT NULL,\n"
            . "  contacted_by BIGINT NOT NULL,\n"
            . "  contacted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "  outcome VARCHAR(20) NOT NULL,\n"
            . "  note VARCHAR(500),\n"
            . "  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "  CONSTRAINT uq_vaccination_followups_tenant UNIQUE (clinic_id, id),\n"
            . "  CONSTRAINT ck_vaccination_followups_outcome CHECK (outcome IN ('booked','refused','no_answer')),\n"
            . "  CONSTRAINT fk_vaccination_followups_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,\n"
            . "  CONSTRAINT fk_vaccination_followups_vaccination_id FOREIGN KEY (clinic_id, vaccination_id) REFERENCES vaccinations (clinic_id, id) ON DELETE RESTRICT,\n"
            . "  CONSTRAINT fk_vaccination_followups_contacted_by FOREIGN KEY (clinic_id, contacted_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'CREATE INDEX ix_vaccination_followups_patient ON vaccination_followups (clinic_id, patient_id)',
        ],
        'pgsql' => [
            "CREATE TABLE vaccination_followups (\n"
            . "  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,\n"
            . "  clinic_id BIGINT NOT NULL,\n"
            . "  patient_id BIGINT NOT NULL,\n"
            . "  vaccination_id BIGINT,\n"
            . "  vaccine_name VARCHAR(150) NOT NULL,\n"
            . "  due_on DATE NOT NULL,\n"
            . "  contacted_by BIGINT NOT NULL,\n"
            . "  contacted_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),\n"
            . "  outcome VARCHAR(20) NOT NULL,\n"
            . "  note VARCHAR(500),\n"
            . "  created_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),\n"
            . "  updated_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),\n"
            . "  CONSTRAINT uq_vaccination_followups_tenant UNIQUE (clinic_id, id),\n"
            . "  CONSTRAINT ck_vaccination_followups_outcome CHECK (outcome IN ('booked','refused','no_answer')),\n"
            . "  CONSTRAINT fk_vaccination_followups_patient_id FOREIGN KEY (clinic_id, patient_id) REFERENCES patients (clinic_id, id) ON DELETE RESTRICT,\n"
            . "  CONSTRAINT fk_vaccination_followups_vaccination_id FOREIGN KEY (clinic_id, vaccination_id) REFERENCES vaccinations (clinic_id, id) ON DELETE RESTRICT,\n"
            . "  CONSTRAINT fk_vaccination_followups_contacted_by FOREIGN KEY (clinic_id, contacted_by) REFERENCES users (clinic_id, id) ON DELETE RESTRICT\n"
            . ")",
            'CREATE INDEX ix_vaccination_followups_patient ON vaccination_followups (clinic_id, patient_id)',
        ],
    ][$driver] ?? null;
    if ($ddl === null) {
        fwrite(STDERR, "unknown driver '$driver'\n");
        exit(1);
    }
    foreach ($ddl as $sql) {
        $runDdl($sql);
    }
    echo "vaccination_followups: created\n";
    $changed++;
    // append-only table: the app reads it and inserts into it, never updates or deletes
    $grantApp('vaccination_followups', 'SELECT, INSERT');
}

// 0005: users.theme (المظهر لكل مستخدم) and notification_reads (اللي اتقرأ في جرس التنبيهات).
$columnIn = static function (string $table, string $column) use ($pdo, $driver): bool {
    if ($driver === 'sqlite') {
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $row) {
            if (strtolower((string)$row['name']) === $column) {
                return true;
            }
        }
        return false;
    }
    if ($driver === 'mysql') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $st->execute([$table, $column]);
        return (int)$st->fetchColumn() > 0;
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?");
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
};

if ($columnIn('users', 'theme')) {
    echo "users.theme: already there\n";
} else {
    $runDdl("ALTER TABLE users ADD COLUMN theme VARCHAR(10) NOT NULL DEFAULT 'light' CHECK (theme IN ('light','dark','system'))");
    echo "users.theme: added (every existing user starts on light)\n";
    $changed++;
}

$tableIs = static function (string $table) use ($pdo, $driver): bool {
    if ($driver === 'sqlite') {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . $table . "'")->fetchColumn() !== false;
    }
    if ($driver === 'mysql') {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$table]);
        return (int)$st->fetchColumn() > 0;
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
    $st->execute([$table]);
    return (int)$st->fetchColumn() > 0;
};

if ($tableIs('notification_reads')) {
    echo "notification_reads: already there\n";
} else {
    $ddl = [
        'sqlite' => [
            "CREATE TABLE notification_reads (\n"
            . "  id INTEGER PRIMARY KEY AUTOINCREMENT,\n"
            . "  clinic_id INTEGER NOT NULL,\n"
            . "  user_id INTEGER NOT NULL,\n"
            . "  notif_key VARCHAR(120) NOT NULL,\n"
            . "  read_at TEXT NOT NULL DEFAULT (strftime('%Y-%m-%d %H:%M:%S','now')) CHECK (read_at IS NULL OR COALESCE(datetime(read_at) = read_at, 0)),\n"
            . "  CONSTRAINT uq_notification_reads UNIQUE (clinic_id, user_id, notif_key),\n"
            . "  CONSTRAINT fk_notification_reads_user FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE CASCADE\n"
            . ")",
            'CREATE INDEX ix_notification_reads_user ON notification_reads (clinic_id, user_id)',
        ],
        'mysql' => [
            "CREATE TABLE notification_reads (\n"
            . "  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,\n"
            . "  clinic_id BIGINT NOT NULL,\n"
            . "  user_id BIGINT NOT NULL,\n"
            . "  notif_key VARCHAR(120) NOT NULL,\n"
            . "  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
            . "  CONSTRAINT uq_notification_reads UNIQUE (clinic_id, user_id, notif_key),\n"
            . "  CONSTRAINT fk_notification_reads_user FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE CASCADE\n"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'CREATE INDEX ix_notification_reads_user ON notification_reads (clinic_id, user_id)',
        ],
        'pgsql' => [
            "CREATE TABLE notification_reads (\n"
            . "  id BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,\n"
            . "  clinic_id BIGINT NOT NULL,\n"
            . "  user_id BIGINT NOT NULL,\n"
            . "  notif_key VARCHAR(120) NOT NULL,\n"
            . "  read_at TIMESTAMP NOT NULL DEFAULT (NOW() AT TIME ZONE 'UTC'),\n"
            . "  CONSTRAINT uq_notification_reads UNIQUE (clinic_id, user_id, notif_key),\n"
            . "  CONSTRAINT fk_notification_reads_user FOREIGN KEY (clinic_id, user_id) REFERENCES users (clinic_id, id) ON DELETE CASCADE\n"
            . ")",
            'CREATE INDEX ix_notification_reads_user ON notification_reads (clinic_id, user_id)',
        ],
    ][$driver] ?? null;
    if ($ddl === null) {
        fwrite(STDERR, "unknown driver '$driver'\n");
        exit(1);
    }
    foreach ($ddl as $sql) {
        $runDdl($sql);
    }
    echo "notification_reads: created\n";
    $changed++;
    // the app reads it, inserts a key when the bell is opened, and deletes its own keys when it marks again
    $grantApp('notification_reads', 'SELECT, INSERT, DELETE');
}

// 0006: الفحوصات — exam_enc و follow_up_on و appointment_id و key_version، ومفتاح تشفير النص الطبي.
foreach (['exam_enc' => 'TEXT', 'follow_up_on' => 'DATE', 'appointment_id' => 'BIGINT',
          'key_version' => 'INTEGER NOT NULL DEFAULT 1'] as $col => $type) {
    if ($columnIn('visits', $col)) {
        echo "visits.$col: already there\n";
    } else {
        $runDdl('ALTER TABLE visits ADD COLUMN ' . $col . ' ' . $type);
        echo "visits.$col: added\n";
        $changed++;
    }
}
// ربط الفحص بالموعد كقيد فعلي (SQLite مش بيدعم إضافة قيد بعد إنشاء الجدول، وهناك القيد موجود في ملف الإنشاء).
if ($driver !== 'sqlite') {
    $hasFk = false;
    try {
        if ($driver === 'mysql') {
            $st = $ddlPdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?');
            $st->execute(['visits', 'fk_visits_appointment_id']);
        } else {
            $st = $ddlPdo->prepare('SELECT COUNT(*) FROM pg_constraint WHERE conname = ?');
            $st->execute(['fk_visits_appointment_id']);
        }
        $hasFk = (int)$st->fetchColumn() > 0;
    } catch (Throwable $e) {
        $hasFk = false;
    }
    if ($hasFk) {
        echo "visits -> appointments: fk already there\n";
    } else {
        $runDdl('ALTER TABLE visits ADD CONSTRAINT fk_visits_appointment_id FOREIGN KEY (clinic_id, appointment_id) REFERENCES appointments (clinic_id, id) ON DELETE RESTRICT');
        echo "visits -> appointments: fk added\n";
        $changed++;
    }
}

// 0007: المواعيد زي الفحوصات — الطبيب يشوف مواعيده هو بس، والأدمن والمدير بيشوفوا الكل.
$apptPerm = $pdo->query("SELECT id FROM permissions WHERE code = 'appointment.read_all'")->fetchColumn();
if ($apptPerm === false || $apptPerm === null) {
    $pdo->exec("INSERT INTO permissions (code, description_en, description_ar) VALUES ('appointment.read_all', 'View every doctor''s appointments', 'عرض مواعيد كل الأطباء')");
    $apptPerm = (int)$pdo->lastInsertId();
    echo "permission appointment.read_all: added\n";
    $changed++;
} else {
    echo "permission appointment.read_all: already there\n";
}
foreach (['admin', 'manager'] as $roleCode) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.clinic_id = rp.clinic_id AND r.id = rp.role_id WHERE r.code = ? AND rp.permission_id = ?');
    $st->execute([$roleCode, (int)$apptPerm]);
    if ((int)$st->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO role_permissions (clinic_id, role_id, permission_id) SELECT r.clinic_id, r.id, ? FROM roles r WHERE r.code = ?')
            ->execute([(int)$apptPerm, $roleCode]);
        echo "role $roleCode: appointment.read_all granted\n";
        $changed++;
    }
}

// visit.read_all: الفحوصات لكل الأطباء — للأدمن والمدير بس. الطبيب بيشوف فحوصاته هو.
$permId = $pdo->query("SELECT id FROM permissions WHERE code = 'visit.read_all'")->fetchColumn();
if ($permId === false || $permId === null) {
    $pdo->exec("INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.read_all', 'View every doctor''s clinical notes', 'عرض الفحوصات لكل الأطباء')");
    $permId = (int)$pdo->lastInsertId();
    echo "permission visit.read_all: added\n";
    $changed++;
} else {
    echo "permission visit.read_all: already there\n";
}
foreach (['admin', 'manager'] as $roleCode) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.clinic_id = rp.clinic_id AND r.id = rp.role_id WHERE r.code = ? AND rp.permission_id = ?');
    $st->execute([$roleCode, (int)$permId]);
    if ((int)$st->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO role_permissions (clinic_id, role_id, permission_id) SELECT r.clinic_id, r.id, ? FROM roles r WHERE r.code = ?')
            ->execute([(int)$permId, $roleCode]);
        echo "role $roleCode: visit.read_all granted\n";
        $changed++;
    }
}

// 0008: الفحص الكامل — العلامات الحيوية، حقول زيادة حسب النوع، حقول الوصفة، والمرفقات.
foreach (['temp_c' => 'NUMERIC(4,1)', 'heart_rate' => 'INTEGER', 'resp_rate' => 'INTEGER',
          'mucous' => 'VARCHAR(20)', 'crt' => 'VARCHAR(10)', 'hydration' => 'VARCHAR(20)',
          'bcs' => 'SMALLINT', 'pain' => 'SMALLINT', 'extras_enc' => 'TEXT',
          'follow_up_appointment_id' => 'INTEGER'] as $col => $type) {
    if ($columnIn('visits', $col)) {
        echo "visits.$col: already there\n";
    } else {
        $runDdl('ALTER TABLE visits ADD COLUMN ' . $col . ' ' . $type);
        echo "visits.$col: added\n";
        $changed++;
    }
}
foreach (['route' => 'VARCHAR(20)', 'injected_in_clinic' => 'INTEGER NOT NULL DEFAULT 0',
          'sort_order' => 'INTEGER NOT NULL DEFAULT 0'] as $col => $type) {
    if ($columnIn('visit_medications', $col)) {
        echo "visit_medications.$col: already there\n";
    } else {
        $runDdl('ALTER TABLE visit_medications ADD COLUMN ' . $col . ' ' . $type);
        echo "visit_medications.$col: added\n";
        $changed++;
    }
}

// الجداول الجديدة بتتقرا من ملف الإنشاء نفسه، فالتعريف واحد ومش بيتكرر هنا.
$migrationFile = rtrim(dirname(__DIR__), '/') . '/migrations/0001_initial.' . $driver . '.sql';
$schemaFor = static function (string $table) use ($migrationFile): array {
    $sql = (string)@file_get_contents($migrationFile);
    if ($sql === '') {
        return [];
    }
    $out = [];
    foreach (preg_split('/;\s*\n/', $sql) ?: [] as $stmt) {
        $lines = [];
        foreach (explode("\n", trim($stmt)) as $line) {
            if (str_starts_with(ltrim($line), '--')) {
                continue;
            }
            $lines[] = $line;
        }
        $stmt = trim(implode("\n", $lines));
        if ($stmt === '') {
            continue;
        }
        if (preg_match('/^(CREATE TABLE|CREATE (UNIQUE )?INDEX) ' . preg_quote($table, '/') . '\b/', $stmt) === 1) {
            $out[] = $stmt;
        }
    }
    return $out;
};
foreach (['species_exam_fields' => 'SELECT, INSERT, UPDATE, DELETE',
          'visit_attachments' => 'SELECT, INSERT, DELETE'] as $table => $privs) {
    if ($tableIs($table)) {
        echo "$table: already there\n";
        continue;
    }
    $stmts = $schemaFor($table);
    if ($stmts === []) {
        fwrite(STDERR, "مش لاقي تعريف الجدول $table في migrations/0001_initial.$driver.sql\n");
        exit(1);
    }
    foreach ($stmts as $sql) {
        $runDdl($sql);
    }
    echo "$table: created\n";
    $changed++;
    $grantApp($table, $privs);
}

// حقول الفحص الزيادة حسب النوع: بتتحط لكل عيادة لسه مفيهاش ولا واحد.
$fieldCount = (int)$pdo->query('SELECT COUNT(*) FROM species_exam_fields')->fetchColumn();
if ($fieldCount > 0) {
    echo "species_exam_fields: already seeded\n";
} else {
    $fields = [
        ['bird', 'feathers', 'حالة الريش', 'select', null, 'طبيعي,تالف,منتوف', 10],
        ['bird', 'resp_sound', 'أصوات التنفس', 'select', null, 'طبيعية,صفير,خرخرة', 20],
        ['bird', 'crop', 'الحوصلة', 'text', null, null, 30],
        ['bird', 'egg_note', 'إنتاج البيض', 'text', null, null, 40],
        ['rabbit', 'dental', 'حالة الأسنان', 'select', null, 'طبيعية,زائدة,تسوس', 10],
        ['rabbit', 'droppings', 'الفضلات', 'select', null, 'طبيعية,قليلة,إسهال', 20],
        ['dog', 'dental', 'حالة الأسنان', 'select', null, 'سليمة,جير,تسوس,التهاب لثة', 10],
        ['cat', 'dental', 'حالة الأسنان', 'select', null, 'سليمة,جير,تسوس,التهاب لثة', 10],
        ['horse', 'hoof', 'الحوافر', 'select', null, 'سليمة,تشقق,التهاب', 10],
        ['horse', 'gait', 'المشية', 'select', null, 'طبيعية,عرج', 20],
        ['donkey', 'hoof', 'الحوافر', 'select', null, 'سليمة,تشقق,التهاب', 10],
        ['donkey', 'gait', 'المشية', 'select', null, 'طبيعية,عرج', 20],
        ['camel', 'hoof', 'الحوافر', 'select', null, 'سليمة,تشقق,التهاب', 10],
        ['camel', 'gait', 'المشية', 'select', null, 'طبيعية,عرج', 20],
        ['cattle', 'rumen', 'حركة الكرش', 'select', null, 'طبيعية,ضعيفة,متوقفة', 10],
        ['cattle', 'hoof', 'الحوافر', 'select', null, 'سليمة,تشقق,التهاب', 20],
        ['sheep', 'rumen', 'حركة الكرش', 'select', null, 'طبيعية,ضعيفة,متوقفة', 10],
        ['sheep', 'hoof', 'الحوافر', 'select', null, 'سليمة,تشقق,التهاب', 20],
        ['goat', 'rumen', 'حركة الكرش', 'select', null, 'طبيعية,ضعيفة,متوقفة', 10],
        ['goat', 'hoof', 'الحوافر', 'select', null, 'سليمة,تشقق,التهاب', 20],
    ];
    $ins = $pdo->prepare('INSERT INTO species_exam_fields (clinic_id, species_code, code, label_ar, kind, unit, options, sort_order)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($pdo->query('SELECT id FROM clinics')->fetchAll(PDO::FETCH_COLUMN) as $cidRow) {
        foreach ($fields as $f) {
            $ins->execute([(int)$cidRow, $f[0], $f[1], $f[2], $f[3], $f[4], $f[5], $f[6]]);
        }
    }
    echo 'species_exam_fields: seeded (' . count($fields) . " fields per clinic)\n";
    $changed++;
}

// visit.read_all: الأدمن بس هو اللي بيشوف فحوصات كل الأطباء. أي دور تاني بيشيلها.
$visitAll = $pdo->query("SELECT id FROM permissions WHERE code = 'visit.read_all'")->fetchColumn();
if ($visitAll === false || $visitAll === null) {
    $pdo->exec("INSERT INTO permissions (code, description_en, description_ar) VALUES ('visit.read_all', 'View every doctor''s examinations', 'عرض فحوصات كل الأطباء')");
    $visitAll = (int)$pdo->lastInsertId();
    echo "permission visit.read_all: added\n";
    $changed++;
}
$st = $pdo->prepare('SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.clinic_id = rp.clinic_id AND r.id = rp.role_id WHERE r.code = ? AND rp.permission_id = ?');
$st->execute(['admin', (int)$visitAll]);
if ((int)$st->fetchColumn() === 0) {
    $pdo->prepare('INSERT INTO role_permissions (clinic_id, role_id, permission_id) SELECT r.clinic_id, r.id, ? FROM roles r WHERE r.code = ?')
        ->execute([(int)$visitAll, 'admin']);
    echo "role admin: visit.read_all granted\n";
    $changed++;
}
$revoke = $pdo->prepare('DELETE FROM role_permissions WHERE permission_id = ? AND role_id IN (SELECT id FROM roles WHERE code <> ?)');
$revoke->execute([(int)$visitAll, 'admin']);
if ($revoke->rowCount() > 0) {
    echo 'visit.read_all: removed from ' . $revoke->rowCount() . " role(s) that are not the administrator\n";
    $changed++;
}

$keyFile = rtrim(dirname(__DIR__), '/') . '/storage/keys/clinical.key';
if (is_file($keyFile)) {
    echo "clinical key: already there\n";
} else {
    $keyDir = dirname($keyFile);
    if (!is_dir($keyDir)) {
        @mkdir($keyDir, 0700, true);
    }
    $fh = @fopen($keyFile, 'xb');
    if ($fh === false) {
        fwrite(STDERR, "clinical key: could not create storage/keys/clinical.key — check permissions\n");
        exit(1);
    }
    fwrite($fh, base64_encode(random_bytes(32)) . "\n");
    fclose($fh);
    @chmod($keyFile, 0600);
    echo "clinical key: created (storage/keys/clinical.key, 0600) — back it up: without it the clinical text cannot be read\n";
    $changed++;
}

echo $changed === 0 ? "nothing to do, the database is up to date\n" : "done: $changed change(s)\n";
exit(0);
