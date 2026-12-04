<?php
declare(strict_types=1);

/**
 * Test runner, no composer. Run:  php tests/run.php [filter]
 * Each file in tests/cases/ registers tests with test('name', function () { ... }).
 * Helpers: ok($cond,$msg) eq($actual,$expected,$msg) has($haystack,$needle,$msg) lacks($haystack,$needle,$msg)
 * Database: sqlite in a temp file by default. For MySQL/PostgreSQL set CLINIC_TEST_DRIVER, CLINIC_TEST_HOST,
 * CLINIC_TEST_PORT, CLINIC_TEST_USER and CLINIC_TEST_PASS (a user allowed to CREATE/DROP DATABASE). The runner
 * creates a throwaway database named clinic_test_<random> and drops it at the end. It never touches your real database.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only');
}
error_reporting(E_ALL);
ob_start(); // tests must not emit output before session_start(); results go straight to STDOUT
ini_set('display_errors', '1');
$root = dirname(__DIR__);
require $root . '/src/autoload.php';
require __DIR__ . '/TestEnv.php';
require __DIR__ . '/TestClient.php';

final class AssertionFailed extends Exception
{
}

$GLOBALS['__tests'] = [];

function out(string $s): void
{
    fwrite(STDOUT, $s);
}

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = [$name, $fn];
}

function ok(bool $cond, string $msg = 'condition is false'): void
{
    if (!$cond) {
        throw new AssertionFailed($msg);
    }
}

function eq(mixed $actual, mixed $expected, string $msg = ''): void
{
    if ($actual !== $expected) {
        throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function has(string $haystack, string $needle, string $msg = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . 'missing ' . var_export($needle, true));
    }
}

function lacks(string $haystack, string $needle, string $msg = ''): void
{
    if (str_contains($haystack, $needle)) {
        throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . 'must not contain ' . var_export($needle, true));
    }
}

foreach (glob(__DIR__ . '/cases/*.php') ?: [] as $file) {
    require $file;
}

$filter = $argv[1] ?? '';
$pass = $fail = 0;
$driver = getenv('CLINIC_TEST_DRIVER') ?: 'sqlite';
out("PHP " . PHP_VERSION . ", engine: $driver\n");
foreach ($GLOBALS['__tests'] as [$name, $fn]) {
    if ($filter !== '' && stripos($name, $filter) === false) {
        continue;
    }
    try {
        TestEnv::fresh();   // clean clock, session and rate-limit state before every test
        $fn();
        $pass++;
        out("PASS  $name\n");
    } catch (Throwable $e) {
        $fail++;
        out("FAIL  $name\n      " . get_class($e) . ': ' . $e->getMessage() . ($e instanceof AssertionFailed ? '' : ' @ ' . basename($e->getFile()) . ':' . $e->getLine()) . "\n");
    }
}
TestEnv::cleanup();
out("\n$pass passed, $fail failed\n");
exit($fail > 0 ? 1 : 0);
