<?php
declare(strict_types=1);

/**
 * Minimal PSR-4 style autoloader: Clinic\Core\Db -> src/Core/Db.php.
 * Only files under src/ are ever loaded. No composer.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Clinic\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $rel = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/', $rel)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', $rel) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require_once __DIR__ . '/helpers.php';
