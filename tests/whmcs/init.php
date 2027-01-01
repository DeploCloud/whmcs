<?php
// The init.php of the simulated WHMCS: every page, the cron and our callback.php start from here.
// What it does comes from spec/*.md; a number such as M18 or L91 names the fact there.

const SIMULATOR = '/tests/whmcs';

date_default_timezone_set('America/New_York'); // E20: not the clock of MySQL
// E28: WHMCS hides the warnings of a module, the simulator does not.
set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    return preg_match('~^/(libraries|tmp/bench/theme)/~', $file) ? true : throw new ErrorException($message, 0, $level, $file, $line);
});
require_once '/libraries/vendor/autoload.php';
require_once SIMULATOR . '/classes.php';
spl_autoload_register(fn (string $class) => is_file($file = SIMULATOR . "/$class.php") && require $file);

use WHMCS\Database\Capsule;

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'unix_socket' => getenv('WHMCS_DB'), 'host' => 'localhost', 'database' => 'whmcs', 'username' => 'root', 'password' => '',
    'charset' => 'utf8', 'collation' => 'utf8_unicode_ci', 'prefix' => '',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

define('WHMCS', true);

/**
 * Nobody knows how WHMCS behaves for the facts marked ASSUMED. True when this run plays the other way ("Else" in the spec).
 * It also notes the fact, so that the bench repeats the test with it the other way.
 */
function otherwise(string $fact): bool
{
    file_put_contents(getenv('BENCH_DIR') . '/met', "$fact\n", FILE_APPEND);
    return @file_get_contents(getenv('BENCH_DIR') . '/other') === $fact;
}

function versionIs(string ...$versions): bool
{
    return in_array(getenv('WHMCS_VERSION'), $versions, true);
}

function setting(string $name): string
{
    return (string) Capsule::table('tblconfiguration')->where('setting', $name)->value('value');
}

/** E10, E11: WHMCS wants the strict mode of MySQL off, and some shops leave it on. */
function databaseMode(): void
{
    Capsule::statement("SET SESSION sql_mode = '" . (otherwise('E11') ? 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO' : '') . "'");
}

/** Not the real cipher, which is not public: like the real one, text that was never encrypted comes back as garbage (L95). */
function encrypt(string $text): string
{
    $salt = random_bytes(8);
    return base64_encode($salt . ($text ^ str_pad('', strlen($text), hash('sha256', $salt, true))));
}

function decrypt(string $text): string
{
    $bytes = (string) base64_decode($text);
    $cipher = substr($bytes, 8);
    return $cipher ^ str_pad('', strlen($cipher), hash('sha256', substr($bytes, 0, 8), true));
}

function logModuleCall($module, $action, $requestString, $responseData, $processedData = '', $replaceVars = []): void
{
    if (setting('ModuleLog') !== 'on') { // M49
        return;
    }
    $text = fn (mixed $value): string => str_replace($replaceVars, array_map(fn ($secret) => str_repeat('*', strlen($secret)), $replaceVars), is_scalar($value) ? (string) $value : print_r($value, true));
    Capsule::table('tblmodulelog')->insert(['date' => date('Y-m-d H:i:s'), 'module' => $module, 'action' => $action, 'request' => $text($requestString), 'response' => $text($responseData), 'arrdata' => $text($processedData)]);
}

function logActivity($message, $clientId = 0): void
{
    Capsule::table('tblactivitylog')->insert(['date' => date('Y-m-d H:i:s'), 'description' => $message, 'user' => 'System', 'userid' => $clientId, 'ipaddr' => '']);
}

function localAPI(string $command, array $values = [], $admin = null): array
{
    return Api::run($command, $values);
}

function add_hook(string $point, int $priority, callable $work): void
{
    $GLOBALS['hooks'][$point][$priority][] = $work;
}

/** The themes call it for their links. */
function routePath(string $route, ...$with): string
{
    return implode('/', ["/index.php?rp=/$route", ...$with]);
}

/** @return array what the hooks answered, lower priority numbers first (L100) */
function run_hook(string $point, array $vars): array
{
    $byPriority = $GLOBALS['hooks'][$point] ?? [];
    ksort($byPriority);
    return array_values(array_filter(array_map(fn (callable $work) => $work($vars), array_merge(...array_values($byPriority)))));
}

/** M50: WHMCS notes the modules with a hooks.php when Module Settings are saved, and loads those on every page. */
function loadHooks(): void
{
    foreach (array_filter(explode(',', setting('ModuleHooks'))) as $module) {
        require_once "/whmcs/modules/servers/$module/hooks.php";
    }
}

/** E32 to E35: pages WHMCS shows instead of running the file somebody called. */
function stopForEverybody(): void
{
    $page = function (string $text, int $status, string ...$headers): never {
        // Without a status of its own, PHP answers 200.
        $status === 200 || http_response_code($status);
        array_map('header', $headers);
        exit("<!DOCTYPE html><html><body><h1>$text</h1></body></html>");
    };
    if (setting('Version') !== getenv('WHMCS_VERSION')) {
        $page('Down for Maintenance (Err2)<br>An upgrade is currently in progress', otherwise('E34') ? 200 : 503);
    }
    if (Capsule::table('tblbannedips')->where('ip', $_SERVER['REMOTE_ADDR'])->exists()) {
        otherwise('E35') ? $page('Your IP has been banned', 200) : $page('', 302, 'Location: /banned.php');
    }
    if (setting('MaintenanceMode') === 'on' && otherwise('E32')) {
        $page('Down for Maintenance', 200);
    }
}

if (PHP_SAPI !== 'cli') {
    set_exception_handler(function (Throwable $e): void {
        while (ob_get_level()) {
            ob_end_clean();
        }
        http_response_code(otherwise('E29') ? 200 : 500);
        error_log("Uncaught {$e->getMessage()} in {$e->getFile()}:{$e->getLine()}");
        echo '<!DOCTYPE html><html><body><h1>Oops!</h1></body></html>';
    });
    databaseMode();
    if (otherwise('E30')) {
        echo "\xEF\xBB\xBF"; // the byte-order mark of somebody's hook file
    }
    stopForEverybody();
    loadHooks();
}
