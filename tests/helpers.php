<?php
// The words the tests are written in: what people do in the shop, and what they can read afterwards.

final class Failed extends Exception
{
}

const COMMANDS = ['Create' => 'CreateAccount', 'Suspend' => 'SuspendAccount', 'Unsuspend' => 'UnsuspendAccount', 'Terminate' => 'TerminateAccount', 'Change Package' => 'ChangePackage'];

/** Changes a setting of WHMCS. */
function set(string $name, string $value): void
{
    global $db;
    $db->prepare('REPLACE INTO tblconfiguration (setting, value) VALUES (?, ?)')->execute([$name, $value]);
}

/** Staff change the server in WHMCS: columns of tblservers, as typed. */
function server(array $change, int $id = SERVER_ID): void
{
    foreach ($change as $column => $value) {
        $saved = ['password' => 'encrypt', 'accesshash' => [Module::class, 'savedAccessHash']][$column] ?? fn ($value) => $value;
        WHMCS\Database\Capsule::table('tblservers')->where('id', $id)->update([$column => $saved($value)]);
    }
}

/** A customer orders. `product`, `setup`, `type` and `client` (a number or the data of a new one), the rest as in Shop::order(). */
function order(array $with = []): object
{
    global $products;
    $client = $with['client'] ?? [];
    $product = Shop::product($with['product'] ?? $products['small'], $with['setup'] ?? 'payment', isset($with['type']) ? ['type' => $with['type']] : []);
    $order = Shop::order(is_int($client) ? $client : Shop::client($client), $product, $with);
    $order->service = $order->services[0];
    return $order;
}

/** An order that is paid and works. @return int the number of the service */
function active(array $with = []): int
{
    global $real;
    $order = order($with);
    Shop::pay($order->invoice);
    for ($i = 0; $real && $i < 60 && status($order->service) !== 'Active'; $i++) {
        sleep(1);
        press($order->service, 'Create');
    }
    same('Active', status($order->service), 'the paid order is active, or ' . json_encode(queue($order->service)));
    return $order->service;
}

/** An order that is paid, and that Deplo is still preparing. Its answer got lost, which spares the wait of Create. */
function preparing(array $with = []): int
{
    fake('set', ['ready_after' => 600, 'lost_answers' => 1]);
    $order = order($with);
    Shop::pay($order->invoice);
    fake('set', ['ready_after' => 0]);
    same('Pending', status($order->service), 'not active yet');
    has('could not answer', queue($order->service)['CreateAccount'] ?? '', 'what the staff read');
    return $order->service;
}

/** Staff press a button in the page of the service. @return string "success" or what they read */
function press(int $service, string $button): string
{
    $result = isset(COMMANDS[$button]) ? Module::command($service, COMMANDS[$button]) : Pages::adminButton($service, $button);
    return $GLOBALS['shown'][] = $result;
}

/** Pays the oldest open invoice of the customer of a service. */
function pay(int $service): void
{
    global $db;
    Shop::pay((int) $db->query('SELECT MIN(id) FROM tblinvoices WHERE status = "Unpaid" AND userid = ' . row($service)['userid'])->fetchColumn());
}

function days(int $days): void
{
    Cron::pass($days);
    Cron::run(daily: true);
}

function row(int $service): array
{
    global $db;
    return $db->query("SELECT * FROM tblhosting WHERE id = $service")->fetch();
}

function status(int $service): string
{
    return row($service)['domainstatus'];
}

/** What is waiting for the staff in the Module Queue: function => error. */
function queue(int $service): array
{
    global $db;
    return $db->query("SELECT module_action, last_attempt_error FROM tblmodulequeue WHERE completed = 0 AND service_id = $service")->fetchAll(PDO::FETCH_KEY_PAIR);
}

function page(int $service, string $theme = 'twenty-one'): string
{
    return $GLOBALS['shown'][] = Pages::service($service, $theme);
}

/** The text our module puts in the page, without HTML, or "" when WHMCS does not ask it. */
function box(int $service): string
{
    $page = new DOMDocument();
    libxml_use_internal_errors(true);
    $page->loadHTML('<?xml encoding="utf-8">' . page($service));
    $box = (new DOMXPath($page))->query('//div[contains(@class, "module-client-area")]')->item(0);
    return trim(preg_replace('~\s+~', ' ', $box->textContent ?? ''));
}

/** Rows of a log of WHMCS: module, activity or emails. */
function logged(string $kind): array
{
    global $db;
    return $db->query('SELECT * FROM ' . ['module' => 'tblmodulelog', 'activity' => 'tblactivitylog', 'emails' => 'tblemails'][$kind] . ' ORDER BY id')->fetchAll();
}

/** What the module wrote for the staff, without the lines of WHMCS. */
function notes(): array
{
    return array_values(preg_grep('~^Deplo: ~', array_column(logged('activity'), 'description')));
}

function bodyOf(string $text): array
{
    return json_decode(substr($text, strpos($text, "\n") + 1), true) ?? [];
}

/** The last thing the module asked Deplo with this action. */
function lastRequest(string $action): array
{
    foreach (array_reverse(logged('module')) as $entry) {
        if ($entry['action'] === $action) {
            return bodyOf($entry['request']);
        }
    }
    throw new Failed("no $action in the module log");
}

function fake(string $command, array $input = []): array
{
    global $fakePort;
    $http = curl_init("http://127.0.0.1:$fakePort/__fake/$command");
    curl_setopt_array($http, [CURLOPT_POSTFIELDS => json_encode((object) $input), CURLOPT_RETURNTRANSFER => true]);
    return json_decode(curl_exec($http), true);
}

/** The next answers of Deplo, whatever it is asked. */
function answers(array ...$answers): void
{
    fake('set', ['answers' => $answers]);
}

function refusal(int $status, string $code, string $owner, string $message = 'Reason.', array $headers = []): array
{
    return ['status' => $status, 'headers' => $headers, 'body' => json_encode(['error' => ['code' => $code, 'message' => $message, 'owner' => $owner]])];
}

/** A service as Deplo has it; null when Deplo never had it. */
function inDeplo(int $service): ?array
{
    return fake('get')['services'][$service] ?? null;
}

/** Deplo makes something happen and calls the module back; the body also has to follow the contract. */
function happens(string $type, int $service, array $with = []): array
{
    global $contract;
    $result = fake('event', ['type' => $type, 'order_id' => (string) $service] + $with);
    same([], $contract->event($result['body']), "the $type event follows the contract");
    return $result;
}

/** The body of an event, to send it by hand. @param int $seconds from now */
function event(string $type, int $service, int $seconds = 0, array $with = []): string
{
    return happens($type, $service, ['only_build' => true, 'created_at' => moment($seconds)] + $with)['body'];
}

function moment(int $seconds): string
{
    return gmdate('Y-m-d\TH:i:s\Z', time() + $seconds);
}

function signature(string $body, ?string $secret = null, ?int $at = null): string
{
    $at ??= time();
    return "t=$at,v1=" . hash_hmac('sha256', "$at.$body", $secret ?? getenv('DEPLO_CALLBACK_SECRET'));
}

/** @return array{int, string} */
function callback(string $body, ?string $signature = null): array
{
    return callbacks([$body], $signature)[0];
}

/** Sends all of them at the same time. @param ?callable $meanwhile runs while they are on their way */
function callbacks(array $bodies, ?string $signature = null, ?callable $meanwhile = null): array
{
    $all = curl_multi_init();
    $requests = array_map(function (string $body) use ($all, $signature) {
        $signature ??= signature($body);
        $http = curl_init(getenv('CALLBACK_URL'));
        curl_setopt_array($http, [CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $signature === '' ? [] : ["X-Deplo-Signature: $signature"]]);
        curl_multi_add_handle($all, $http);
        return $http;
    }, $bodies);
    for ($i = 0; $meanwhile && $i < 30; $i++) {
        curl_multi_exec($all, $running);
        usleep(10_000);
    }
    $meanwhile && $meanwhile();
    do {
        curl_multi_exec($all, $running);
        curl_multi_select($all, 0.1);
    } while ($running);
    return array_map(fn ($http) => [curl_getinfo($http, CURLINFO_RESPONSE_CODE), curl_multi_getcontent($http)], $requests);
}

function same(mixed $expected, mixed $actual, string $what): void
{
    if ($expected !== $actual) {
        throw new Failed("$what\n      expected " . json_encode($expected, JSON_UNESCAPED_SLASHES) . "\n      got      " . json_encode($actual, JSON_UNESCAPED_SLASHES));
    }
}

function has(string $part, mixed $text, string $what): void
{
    if (!is_string($text) || !str_contains($text, $part)) {
        throw new Failed("$what\n      expected to find \"$part\"\n      in " . mb_strimwidth(json_encode($text, JSON_UNESCAPED_SLASHES), 0, 3000, '...'));
    }
}

/** Staff press Test Connection, with this typed in the form instead of the right values. */
function testConnection(array $typed = []): array
{
    global $url;
    $answer = Pages::testConnection($typed + ['hostname' => $url['host'], 'ipaddress' => '', 'username' => '', 'password' => getenv('DEPLO_KEY'), 'accesshash' => getenv('DEPLO_CALLBACK_SECRET'),
        'secure' => $url['scheme'] === 'https' ? 'on' : '', 'port' => $url['port'] ?? null]);
    $GLOBALS['shown'][] = json_encode($answer);
    return $answer;
}
