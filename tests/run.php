<?php
// Calls every function of the module the way WHMCS does, and checks each exchange against the contract.

require __DIR__ . '/Schema.php';

const SERVER_ID = 3;
const FROM_WHMCS = ['CreateAccount' => 'Active', 'SuspendAccount' => 'Suspended', 'UnsuspendAccount' => 'Active', 'TerminateAccount' => 'Terminated'];

$real = getenv('DEPLO_URL') ?: null;
$dir = sys_get_temp_dir() . '/bench';
mkdir($dir);
$webPort = (int) getenv('CALLBACK_PORT') ?: random_int(20000, 39999);
$fakePort = $webPort + 1;
$settings = [
    'WHMCS_DB' => '/tmp/db.sock', 'WHMCS_LANGUAGE_FILE' => "$dir/language", 'WHMCS_URL' => 'https://billing.example.com/', 'WHMCS_MAIL_BROKEN_FLAG' => "$dir/mail-broken",
    'WHMCS_API_BROKEN_FLAG' => "$dir/api-broken",
    'FAKE_STATE' => "$dir/fake.json", 'CALLBACK_URL' => "http://127.0.0.1:$webPort/modules/servers/deplo/callback.php",
    'DEPLO_KEY' => getenv('DEPLO_KEY') ?: 'dpk_bench_' . bin2hex(random_bytes(12)), 'DEPLO_CALLBACK_SECRET' => getenv('DEPLO_CALLBACK_SECRET') ?: 'cbs-bench_' . bin2hex(random_bytes(16)) . 'Z',
    'PHP_CLI_SERVER_WORKERS' => '4',
];
touch($settings['WHMCS_API_BROKEN_FLAG'] . '.off');
foreach ($settings as $name => $value) {
    putenv("$name=$value");
}

$servers = [proc_open(['mariadbd', '--user=mysql', '--skip-networking', '--socket=' . $settings['WHMCS_DB'], '--innodb-buffer-pool-size=32M'],
    [1 => ['file', "$dir/database.log", 'a'], 2 => ['file', "$dir/database.log", 'a']], $pipes)];
for ($i = 0; !isset($db); $i++) {
    try {
        $db = new PDO("mysql:unix_socket={$settings['WHMCS_DB']}", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } catch (PDOException $e) {
        $i < 200 ? usleep(100_000) : throw $e;
    }
}
$db->exec('CREATE DATABASE whmcs CHARACTER SET utf8');
$db->exec('USE whmcs');
$db->exec('CREATE TABLE tblservers (id INT PRIMARY KEY, type TEXT, hostname TEXT, ipaddress TEXT, password TEXT, accesshash TEXT, secure TEXT, port INT NULL)');
$db->exec('CREATE TABLE stub_clients (id INT PRIMARY KEY, data TEXT)');
$db->exec("CREATE TABLE tblhosting (id INT PRIMARY KEY, userid INT NOT NULL, server INT NOT NULL, domain TEXT NOT NULL,
    domainstatus ENUM('Pending','Active','Suspended','Terminated','Cancelled','Fraud','Completed') NOT NULL DEFAULT 'Pending',
    dedicatedip TEXT NOT NULL DEFAULT '', diskusage INT NOT NULL DEFAULT 0, disklimit INT NOT NULL DEFAULT 0, bwusage INT NOT NULL DEFAULT 0,
    bwlimit INT NOT NULL DEFAULT 0, lastupdate DATETIME NULL)");
$db->exec('CREATE TABLE stub_log (id INT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(20), data MEDIUMTEXT)');
function serve(int $port, string ...$args): mixed
{
    global $dir;
    $process = proc_open([PHP_BINARY, '-S', (getenv('CALLBACK_PORT') ? '0.0.0.0' : '127.0.0.1') . ":$port", ...$args], [1 => ['file', "$dir/server.log", 'a'], 2 => ['file', "$dir/server.log", 'a']], $pipes);
    for ($i = 0; $i < 50 && !($open = @fsockopen('127.0.0.1', $port)); $i++) {
        usleep(100_000);
    }
    return $process;
}

$servers[] = serve($webPort, '-t', '/whmcs');
if (!$real) {
    $servers[] = serve($fakePort, __DIR__ . '/fake-deplo.php');
}
$url = parse_url($real ?? "http://127.0.0.1:$fakePort");
$connection = [
    'serverid' => SERVER_ID, 'serverip' => '', 'serverhostname' => $url['host'], 'serverusername' => '', 'serverpassword' => $settings['DEPLO_KEY'],
    'serveraccesshash' => $settings['DEPLO_CALLBACK_SECRET'], 'serversecure' => $url['scheme'] === 'https', 'serverport' => (string) ($url['port'] ?? ''),
];

// Server 9 is another Deplo, which is off.
$db->prepare("INSERT INTO tblservers VALUES (?, 'deplo', ?, '', ?, ?, ?, ?), (9, 'deplo', '127.0.0.1', '', 'eA==', 'another-deplo-of-the-same-whmcs-43-letters_', '', 9), (10, 'cpanel', 'cpanel.example.com', '', 'eA==', 'x', 'on', NULL)")
    ->execute([SERVER_ID, $connection['serverhostname'], base64_encode($settings['DEPLO_KEY']), $settings['DEPLO_CALLBACK_SECRET'], $connection['serversecure'] ? 'on' : '', $connection['serverport'] ?: null]);

$nextId = $real ? time() : 1000;

/** A row of tblhosting plus what WHMCS knows about its client and product. */
function order(array $with = []): array
{
    global $db, $nextId, $products;
    $id = ++$nextId;
    $service = $with + [
        'id' => $id, 'userid' => $id + 500_000, 'domain' => '', 'product' => $products['small'], 'options' => [],
        'client' => ['firstname' => 'Mario', 'lastname' => 'Rossi', 'email' => "mario.$id@example.com", 'language' => 'italian'],
    ];
    $db->prepare('INSERT INTO tblhosting (id, userid, server, domain) VALUES (?, ?, ?, ?)')->execute([$id, $service['userid'], $with['server'] ?? SERVER_ID, $service['domain']]);
    $db->prepare('REPLACE INTO stub_clients VALUES (?, ?)')->execute([$service['userid'], json_encode($service['client'])]);
    return $service;
}

/** Someone saves the client in WHMCS. */
function clientEdit(array $service, array $change): void
{
    $new = $change + $service['client'];
    foreach ($GLOBALS['stub_hooks']['ClientEdit'] ?? throw new Exception('no ClientEdit hook') as $hook) {
        $hook(['userid' => $service['userid'], 'olddata' => $service['client']] + $new);
    }
}

/** Staff, or WHMCS itself, change the status without asking the module. */
function setStatus(array $service, string $status): void
{
    global $db;
    $db->prepare('UPDATE tblhosting SET domainstatus = ? WHERE id = ?')->execute([$status, $service['id']]);
}

/** The cron of WHMCS, which runs every five minutes. */
function cron(): void
{
    foreach ($GLOBALS['stub_hooks']['AfterCronJob'] ?? throw new Exception('no AfterCronJob hook') as $hook) {
        $hook([]);
    }
}

function whmcs(string $function, ?array $service = null, array $override = []): mixed
{
    global $connection, $db;
    $params = $connection + ($service === null ? [] : [
        'serviceid' => $service['id'], 'userid' => $service['userid'], 'pid' => 1, 'domain' => $service['domain'],
        'username' => 'mariorossi', 'password' => 'whmcs-made-this-password', 'producttype' => 'other', 'moduletype' => 'deplo',
        'configoption1' => $service['product'], 'configoptions' => $service['options'], 'customfields' => [], 'clientsdetails' => $service['client'],
    ]);
    $result = ('deplo_' . $function)($override + $params);
    if ($result === 'success' && isset(FROM_WHMCS[$function])) {
        $db->prepare('UPDATE tblhosting SET domainstatus = ? WHERE id = ?')->execute([FROM_WHMCS[$function], $service['id']]);
    }
    $GLOBALS['shown'][] = json_encode($result);
    return $result;
}

function row(array $service): array
{
    global $db;
    return $db->query('SELECT * FROM tblhosting WHERE id = ' . $service['id'])->fetch();
}

function logged(string $kind): array
{
    global $db;
    return array_map(fn ($r) => json_decode($r['data'], true), $db->query("SELECT data FROM stub_log WHERE kind = '$kind' ORDER BY id")->fetchAll());
}

function fake(string $command, array $input = []): array
{
    global $fakePort;
    $http = curl_init("http://127.0.0.1:$fakePort/__fake/$command");
    curl_setopt_array($http, [CURLOPT_POSTFIELDS => json_encode((object) $input), CURLOPT_RETURNTRANSFER => true]);
    return json_decode(curl_exec($http), true);
}

/** Deplo makes something happen and calls the module back; the body also has to follow the contract. */
function happens(string $type, array $service, array $with = []): array
{
    global $contract;
    $result = fake('event', ['type' => $type, 'order_id' => (string) $service['id']] + $with);
    same([], $contract->event($result['body']), "the $type event follows the contract");
    return $result;
}

function callback(string $body, ?string $signature = null, ?int $at = null, ?string $secret = null): array
{
    $at ??= time();
    $signature ??= "t=$at,v1=" . hash_hmac('sha256', "$at.$body", $secret ?? getenv('DEPLO_CALLBACK_SECRET'));
    $http = curl_init(getenv('CALLBACK_URL'));
    curl_setopt_array($http, [CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $signature === '' ? [] : ["X-Deplo-Signature: $signature"]]);
    $text = curl_exec($http);
    return [curl_getinfo($http, CURLINFO_RESPONSE_CODE), $text];
}

function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new Exception("$what\n      expected " . json_encode($expected, JSON_UNESCAPED_SLASHES) . "\n      got      " . json_encode($actual, JSON_UNESCAPED_SLASHES));
    }
}

function has(string $part, mixed $text, string $what): void
{
    if (!is_string($text) || !str_contains($text, $part)) {
        throw new Exception("$what\n      expected to find \"$part\"\n      in " . json_encode($text, JSON_UNESCAPED_SLASHES));
    }
}

/** Every exchange in the module log, as WHMCS would show it, against the contract. */
function checkContract(): void
{
    global $contract;
    foreach (logged('module') as $entry) {
        if (!preg_match('~^(\S+) \S+?/hooks/billing/v1(\S*)\n?(.*)$~s', $entry['requestString'], $request) || !preg_match('~^HTTP (\d+)\n(.*)$~s', $entry['responseData'], $response)) {
            continue;
        }
        same([], $contract->exchange($request[1], $request[2], $request[3], (int) $response[1], $response[2]), "{$entry['action']} follows the contract");
    }
}

/**
 * @param string $where `any` also runs against a real Deplo, `live` only there, when its callbacks arrive
 * (CALLBACK_PORT), `fake` needs the stand-in, `fault` breaks the contract on purpose
 */
function test(string $name, string $where, callable $body): void
{
    global $db, $real, $results, $argv, $shown, $settings;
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
    $db->exec('DELETE FROM stub_log');
    $shown = [];
    $started = microtime(true);
    try {
        $real || fake('reset');
        $body();
        if ($where !== 'fault') {
            checkContract();
        }
        $everything = json_encode($db->query('SELECT data FROM stub_log')->fetchAll()) . implode($shown);
        $everything = preg_replace('~\\\\*"replaceVars\\\\*":\[.*?\]~', '', $everything);
        foreach ([$settings['DEPLO_KEY'], $settings['DEPLO_CALLBACK_SECRET'], 'whmcs-made-this-password'] as $secret) {
            same(false, str_contains($everything, $secret), 'no key, secret or password in logs and messages');
        }
        $results[$name] = true;
        printf("  ok    %s (%.1fs)\n", $name, microtime(true) - $started);
    } catch (Throwable $e) {
        $results[$name] = false;
        printf("  FAIL  %s\n      %s\n", $name, $e->getMessage() . ($e instanceof Exception ? '' : " at {$e->getFile()}:{$e->getLine()}"));
    }
}

$contract = new Schema(__DIR__ . '/contract.json');
$results = [];
$products = ['small' => getenv('DEPLO_PRODUCT') ?: 'n8n-small', 'large' => getenv('DEPLO_BIGGER_PRODUCT') ?: 'n8n-large'];

require '/whmcs/init.php';
if (is_file('/whmcs/modules/servers/deplo/deplo.php')) {
    require '/whmcs/modules/servers/deplo/deplo.php';
    @include '/whmcs/modules/servers/deplo/hooks.php';
}
if ($real && !getenv('DEPLO_PRODUCT') && function_exists('deplo_ProductLoader')) {
    $products = array_fill_keys(['small', 'large'], (string) array_key_first(deplo_ProductLoader($connection)));
}
echo $real ? "Against $real\n" : "Against the stand-in\n";
require __DIR__ . '/cases.php';

foreach ($servers as $server) {
    proc_terminate($server);
}
$failed = count(array_filter($results, fn ($ok) => !$ok));
printf("\n%d passed, %d failed (PHP %s)\n", count($results) - $failed, $failed, PHP_VERSION);
if ($failed && is_file("$dir/server.log")) {
    echo implode("\n", preg_grep('~(Warning|Fatal|Notice|Deprecated|Uncaught)~', file("$dir/server.log", FILE_IGNORE_NEW_LINES))), "\n";
}
exit($failed || !$results ? 1 : 0);
