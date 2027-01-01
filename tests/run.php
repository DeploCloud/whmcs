<?php
// Runs the tests of cases/ on the simulated WHMCS of whmcs/, and checks each exchange with Deplo against the contract.
// A test that meets a fact nobody is sure about (ASSUMED in the spec) runs again with that fact the other way.

require __DIR__ . '/Schema.php';
require __DIR__ . '/helpers.php';

const SERVER_ID = 3;
const BENCH = '/tmp/bench';

$real = getenv('DEPLO_URL') ?: null;
mkdir(BENCH);
$webPort = (int) getenv('CALLBACK_PORT') ?: random_int(20000, 39999);
$fakePort = $webPort + 1;
foreach ([
    'BENCH_DIR' => BENCH, 'WHMCS_DB' => '/tmp/db.sock', 'FAKE_STATE' => BENCH . '/fake.json', 'PHP_CLI_SERVER_WORKERS' => '4',
    'CALLBACK_URL' => "http://127.0.0.1:$webPort/modules/servers/deplo/callback.php",
    'DEPLO_KEY' => getenv('DEPLO_KEY') ?: 'dpk_bench_' . bin2hex(random_bytes(12)),
    'DEPLO_CALLBACK_SECRET' => getenv('DEPLO_CALLBACK_SECRET') ?: 'cbs-bench_' . bin2hex(random_bytes(16)) . 'Z',
] as $name => $value) {
    putenv("$name=$value");
}

// E21: the clock of MySQL is in another time zone than the one of PHP.
$servers = [proc_open(['mariadbd', '--user=mysql', '--skip-networking', '--socket=' . getenv('WHMCS_DB'), '--innodb-buffer-pool-size=32M', '--innodb-flush-log-at-trx-commit=0',
    '--sql-mode=', '--default-time-zone=+05:30'], [1 => ['file', BENCH . '/database.log', 'a'], 2 => ['file', BENCH . '/database.log', 'a']], $pipes)];
for ($i = 0; !isset($db); $i++) {
    try {
        $db = new PDO('mysql:unix_socket=' . getenv('WHMCS_DB'), 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } catch (PDOException $e) {
        $i < 200 ? usleep(100_000) : throw $e;
    }
}
$db->exec('CREATE DATABASE whmcs CHARACTER SET utf8 COLLATE utf8_unicode_ci');
$db->exec('USE whmcs');
$db->exec(file_get_contents(__DIR__ . '/whmcs/schema.sql'));
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
// A real Deplo remembers the numbers of every run before this one.
$firstId = $real ? time() : 1000;
$db->exec("ALTER TABLE tblhosting AUTO_INCREMENT = $firstId");
$db->exec('ALTER TABLE tblclients AUTO_INCREMENT = ' . ($firstId + 500_000));

function serve(int $port, string ...$args): mixed
{
    $log = ['file', BENCH . '/server.log', 'a'];
    $address = (getenv('CALLBACK_PORT') ? '0.0.0.0' : '127.0.0.1') . ":$port";
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', $address, ...$args], [1 => $log, 2 => $log], $pipes);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100_000);
    }
    return $process;
}

$servers[] = serve($webPort, '-t', '/whmcs');
if (!$real) {
    $servers[] = serve($fakePort, __DIR__ . '/fake-deplo.php');
}
$url = parse_url($real ?? "http://127.0.0.1:$fakePort");

/** An empty shop: server 9 is another Deplo, which is off. */
function newShop(): void
{
    global $db, $tables, $url;
    $db->exec('DROP TABLE IF EXISTS mod_deplo_events');
    foreach ($tables as $table) {
        $db->exec("DELETE FROM $table");
    }
    databaseMode();
    foreach (['Version' => getenv('WHMCS_VERSION'), 'SystemURL' => 'https://billing.example.com/', 'Language' => 'english', 'ModuleLog' => 'on', 'AutoSuspension' => 'on', 'AutoUnsuspend' => 'on',
        'AutoTermination' => 'on', 'AutoCancellationRequests' => 'on', 'MaintenanceMode' => ''] as $name => $value) {
        set($name, $value);
    }
    $server = $db->prepare("INSERT INTO tblservers (id, name, type, hostname, password, accesshash, secure, port) VALUES (?, 'Example', ?, ?, ?, ?, ?, ?)");
    $server->execute([SERVER_ID, 'deplo', $url['host'], encrypt(getenv('DEPLO_KEY')), Module::savedAccessHash(getenv('DEPLO_CALLBACK_SECRET')), $url['scheme'] === 'https' ? 'on' : '', $url['port'] ?? null]);
    $server->execute([9, 'deplo', '127.0.0.1', encrypt('dpk_other'), Module::savedAccessHash('another-deplo-of-the-same-whmcs-43-letters_'), '', 9]);
    $server->execute([10, 'cpanel', 'cpanel.example.com', encrypt('x'), 'x', 'on', null]);
    $db->exec("INSERT INTO tblservergroups (id, name) VALUES (1, 'Deplo')");
    $db->exec('INSERT INTO tblservergroupsrel (groupid, serverid) VALUES (1, ' . SERVER_ID . ')');
}

/** Every exchange in the module log, as WHMCS would show it, against the contract. */
function checkContract(): void
{
    global $contract;
    foreach (logged('module') as $entry) {
        if (!preg_match('~^(\S+) \S+?/hooks/billing/v1(\S*)\n?(.*)$~s', $entry['request'], $request) || !preg_match('~^HTTP (\d+)\n(.*)$~s', $entry['response'], $response)) {
            continue;
        }
        same([], $contract->exchange($request[1], $request[2], $request[3], (int) $response[1], $response[2]), "{$entry['action']} follows the contract");
    }
}

function checkSecrets(): void
{
    global $db, $shown;
    $everything = implode($shown);
    foreach (['tblmodulelog', 'tblactivitylog', 'tblemails', 'tblmodulequeue'] as $table) {
        $everything .= json_encode($db->query("SELECT * FROM $table")->fetchAll(), JSON_UNESCAPED_SLASHES);
    }
    $passwords = array_filter(array_map('decrypt', $db->query('SELECT password FROM tblhosting')->fetchAll(PDO::FETCH_COLUMN)));
    foreach ([getenv('DEPLO_KEY'), getenv('DEPLO_CALLBACK_SECRET'), ...$passwords] as $secret) {
        same(false, str_contains($everything, $secret), 'no key, secret or password in logs, emails and messages');
    }
}

/** @return ?string why it failed; $met gets the unsure facts it met */
function attempt(callable $body, string $where, string $other, ?array &$met): ?string
{
    global $real, $shown;
    $hooks = $GLOBALS['hooks'] ?? [];
    $_SESSION = [];
    $shown = [];
    file_put_contents(BENCH . '/met', '');
    file_put_contents(BENCH . '/other', $other);
    try {
        newShop();
        $real || fake('reset');
        $body();
        $where === 'fault' || checkContract();
        checkSecrets();
    } catch (Throwable $e) {
        return $e->getMessage() . ($e instanceof Failed ? '' : ' at ' . get_class($e) . " {$e->getFile()}:{$e->getLine()}");
    } finally {
        $GLOBALS['hooks'] = $hooks;
        $met = array_unique(array_filter(explode("\n", file_get_contents(BENCH . '/met'))));
    }
    return null;
}

/**
 * @param string $where `any` also runs against a real Deplo, `live` only there, when its callbacks arrive
 * (CALLBACK_PORT), `fake` needs the stand-in, `fault` breaks the contract on purpose and tests Deplo, not WHMCS
 */
function test(string $name, string $where, callable $body): void
{
    global $real, $results, $runs, $argv;
    static $count = 0;
    [$part, $parts] = explode('/', getenv('PART') ?: '0/1');
    $here = match ($where) {
        'any' => true,
        'live' => $real && getenv('CALLBACK_PORT'),
        default => !$real,
    };
    if (!$here || !str_contains($name, $argv[1] ?? '') || $count++ % $parts !== (int) $part) {
        return;
    }
    $started = microtime(true);
    $failures = array_filter(['' => attempt($body, $where, '', $met)]);
    $runs++;
    if (!$failures && !$real && $where !== 'fault') {
        foreach ($met as $fact) {
            $failures["with $fact the other way: "] = attempt($body, $where, $fact, $ignored);
            $runs++;
        }
    }
    $failures = array_filter($failures);
    $results[$name] = !$failures;
    printf("  %s  %s (%.1fs)\n", $failures ? 'FAIL' : 'ok  ', $name, microtime(true) - $started);
    foreach ($failures as $way => $why) {
        echo "      $way$why\n";
    }
}

$contract = new Schema(__DIR__ . '/contract.json');
$results = [];
$runs = 0;
$products = ['small' => getenv('DEPLO_PRODUCT') ?: 'n8n-small', 'large' => getenv('DEPLO_BIGGER_PRODUCT') ?: 'n8n-large'];

file_put_contents(BENCH . '/other', '');
require '/whmcs/init.php';
newShop();
if ($real && !getenv('DEPLO_PRODUCT')) {
    $products = array_fill_keys(['small', 'large'], (string) array_key_first(Pages::moduleSettings(Shop::product(''))));
}
Shop::product('');
loadHooks();
Module::load('deplo');
echo 'WHMCS ', getenv('WHMCS_VERSION'), ', ', $real ? "against $real\n" : "against the stand-in\n";
foreach (glob(__DIR__ . '/cases/*.php') as $cases) {
    require $cases;
}

foreach ($servers as $server) {
    proc_terminate($server);
}
$failed = count(array_filter($results, fn ($ok) => !$ok));
printf("\n%d passed, %d failed, in %d runs (WHMCS %s, PHP %s)\n", count($results) - $failed, $failed, $runs, getenv('WHMCS_VERSION'), PHP_VERSION);
if ($failed) {
    $problems = preg_grep('~ in /libraries/~', preg_grep('~(Warning|Fatal|Notice|Deprecated|Uncaught)~', file(BENCH . '/server.log', FILE_IGNORE_NEW_LINES)), PREG_GREP_INVERT);
    echo implode("\n", array_unique(preg_replace('~^\[.*?\] ~', '', $problems))), "\n";
}
exit($failed || (!$results && !isset($argv[1])) ? 1 : 0);
