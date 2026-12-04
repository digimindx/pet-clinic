<?php
declare(strict_types=1);

// Front controller: the only PHP file the web server runs. Everything else lives above public/.
if (PHP_SAPI === 'cli-server') {
    // `php -S localhost:8000 -t public public/index.php`: let the built-in server serve real static files itself.
    $p = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $f = __DIR__ . str_replace('/', DIRECTORY_SEPARATOR, $p);
    if ($p !== '/' && is_file($f) && !preg_match('/\.php$/i', $f)) {
        return false;
    }
}
if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('PHP 8.2 or newer is required.');
}
define('CLINIC_ROOT', dirname(__DIR__));
require CLINIC_ROOT . '/src/autoload.php';
Clinic\Core\App::run(CLINIC_ROOT);
