<?php
// A stand-in for the provisioning API v1 of Deplo, for `php -S`. It follows tests/contract.json.
// `/__fake/...` is the bench's own remote control and does not exist in Deplo.

const BASE = '/api/extensions/hosting/hooks/billing/v1';

final class Refusal extends Exception
{
    public function __construct(public int $status, public string $reason, public string $owner, string $message)
    {
        parent::__construct($message);
    }
}

$lock = fopen(getenv('FAKE_STATE') . '.lock', 'c');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$raw = file_get_contents('php://input');

if (str_starts_with($path, '/__fake/')) {
    $input = json_decode($raw, true) ?? [];
    if ($path === '/__fake/reset') {
        save(['services' => [], 'customers' => [], 'answers' => [], 'ready_after' => 0, 'sent_by' => 'deplo']);
        answer(200, []);
    } elseif ($path === '/__fake/set') {
        save(array_merge(load(), $input));
        answer(200, []);
    } elseif ($path === '/__fake/event') {
        answer(200, sendEvent($input));
    }
    return;
}

$state = load();
if ($canned = array_shift($state['answers'])) {
    save($state);
    usleep(($canned['delay_ms'] ?? 0) * 1000);
    http_response_code($canned['status']);
    foreach ($canned['headers'] ?? [] as $name => $value) {
        header("$name: $value");
    }
    echo str_replace('{authorization}', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $canned['body'] ?? '');
    return;
}

try {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ' . getenv('DEPLO_KEY')) {
        throw new Refusal(401, 'invalid_key', 'billing', 'This key is not valid. Create one in Hosting > Integrations.');
    }
    if (!str_starts_with($path, BASE . '/')) {
        throw new Refusal(404, 'not_found', 'billing', 'This address does not exist.');
    }
    flock($lock, LOCK_EX);
    [$status, $body] = route($method, explode('/', substr($path, strlen(BASE) + 1)), $raw);
    answer($status, $body);
} catch (Refusal $e) {
    answer($e->status, ['error' => ['code' => $e->reason, 'message' => $e->getMessage(), 'owner' => $e->owner]]);
}

function load(): array
{
    return json_decode(file_get_contents(getenv('FAKE_STATE')), true);
}

function save(array $state): void
{
    file_put_contents(getenv('FAKE_STATE'), json_encode($state), LOCK_EX);
}

function answer(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
}

function products(): array
{
    $product = fn (string $id, string $name, string $mode, ?string $app, array $limits) => [
        'id' => $id, 'name' => $name, 'mode' => $mode, 'app' => $app, 'limits' => $limits,
        'ip' => ['kind' => $mode === 'app' ? 'shared' : 'dedicated', 'count' => 1],
        'addons' => ['memory_mb', 'dedicated_ips'], 'upgrade_url' => null,
    ];
    return array_column([
        $product('n8n-small', 'n8n Small', 'app', 'n8n', ['cpu_millis' => 1000, 'memory_mb' => 2048, 'disk_gb' => 10]),
        $product('n8n-large', 'n8n Large', 'app', 'n8n', ['cpu_millis' => 2000, 'memory_mb' => 4096, 'disk_gb' => 40]),
        $product('n8n-tiny', 'n8n Tiny', 'app', 'n8n', ['cpu_millis' => 500, 'memory_mb' => 512, 'disk_gb' => 1]),
        $product('wordpress', 'WordPress', 'app', 'wordpress', ['cpu_millis' => 1000, 'memory_mb' => 1024, 'disk_gb' => 10]),
        $product('managed-s', 'Managed S', 'managed', null, ['cpu_millis' => 2000, 'memory_mb' => 6144, 'disk_gb' => 40]),
    ], null, 'id');
}

function now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function route(string $method, array $parts, string $raw): array
{
    $input = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($input)) {
        throw new Refusal(400, 'invalid_request', 'billing', 'The request is not JSON.');
    }
    [$first, $id, $action] = [...$parts, null, null, null];
    return match (true) {
        "$method $first/$id" === 'GET ping/' => [200, ['integration' => ['name' => 'Bench', 'type' => 'whmcs'], 'version' => 'v1']],
        "$method $first/$id" === 'GET products/' => [200, ['products' => array_values(products())]],
        "$method $first/$id" === 'GET usage/' => [200, usagePage()],
        "$method $first/$id" === 'POST services/' => create($input),
        "$method $first/$id" === 'GET services/' => [200, ['services' => servicesOf($_GET['customer_id'] ?? '')]],
        "$method $first/$action" === 'GET services/' => [200, view(find($id))],
        "$method $first/$action" === 'GET services/usage' => [200, usage(find($id))],
        "$method $first/$action" === 'POST services/login-link' => loginLink(find($id)),
        "$method $first" === 'POST services' => [200, view(change($id, (string) $action, $input))],
        "$method $first/$action" === 'GET customers/' => [200, customer($id)],
        "$method $first/$action" === 'PATCH customers/' => updateCustomer($id, $input),
        "$method $first/$action" === 'POST customers/activation-link' => activationLink($id),
        default => throw new Refusal(404, 'not_found', 'billing', 'This address does not exist.'),
    };
}

function create(array $input): array
{
    $state = load();
    $customer = $input['customer'] ?? [];
    foreach (['order_id' => $input, 'product' => $input, 'id' => $customer, 'name' => $customer, 'email' => $customer] as $field => $in) {
        if (!is_string($in[$field] ?? null) || $in[$field] === '') {
            throw new Refusal(400, 'invalid_request', 'billing', "The field $field is missing.");
        }
    }
    $product = products()[$input['product']] ?? throw new Refusal(422, 'product_not_found', 'provider', "The product {$input['product']} does not exist. Create it in Products or check the name in the billing.");
    $same = json_encode([$input['product'], $customer['id'], $input['addons'] ?? [], $input['domain'] ?? null]);
    if ($known = $state['services'][$input['order_id']] ?? null) {
        if ($known['same'] !== $same) {
            throw new Refusal(409, 'order_conflict', 'billing', "Order {$input['order_id']} already exists with other data.");
        }
        $view = view(find($input['order_id']));
        if ($view['state'] === 'failed') {
            $view = view(put(['state' => 'provisioning', 'error' => null, 'ready_on' => microtime(true) + $state['ready_after']] + $known));
        }
        return [$view['state'] === 'provisioning' ? 202 : 200, $view];
    }
    foreach (array_diff(array_keys($input['addons'] ?? []), $product['addons']) as $name) {
        throw new Refusal(422, 'addon_not_available', 'provider', "{$product['name']} does not sell the extra $name.");
    }
    $app = $product['mode'] === 'app';
    $state['customers'][$customer['id']] ??= $customer + ['locale' => 'en', 'activated' => false];
    $state['services'][$input['order_id']] = [
        'order_id' => $input['order_id'], 'customer_id' => $customer['id'], 'state' => 'provisioning', 'mode' => $product['mode'],
        'product' => $product['id'], 'addons' => $input['addons'] ?? [], 'domain' => $input['domain'] ?? null, 'url' => null, 'ip' => '203.0.113.10',
        'team' => $customer['name'] . ($app ? ' apps' : ' Managed'), 'app' => $product['app'], 'error' => null, 'created_at' => now(),
        'ready_at' => null, 'suspended_at' => null, 'delete_after' => null, 'deleted_at' => null,
        'same' => $same, 'ready_on' => microtime(true) + ($app ? $state['ready_after'] : 0),
    ];
    save($state);
    $view = view(find($input['order_id']));
    return [$view['state'] === 'provisioning' ? 202 : 200, $view];
}

function find(string $id): array
{
    $state = load();
    $service = $state['services'][$id] ?? throw new Refusal(404, 'service_not_found', 'billing', "There is no service for order $id.");
    if ($service['state'] === 'provisioning' && microtime(true) >= $service['ready_on']) {
        $service = put(ready($service));
    }
    return $service;
}

function ready(array $service): array
{
    $url = $service['mode'] === 'app' ? "https://{$service['app']}-{$service['order_id']}.apps.example.com" : null;
    return ['state' => 'active', 'ready_at' => now(), 'url' => $url] + $service;
}

function put(array $service): array
{
    $state = load();
    $state['services'][$service['order_id']] = $service;
    save($state);
    return $service;
}

function view(array $service): array
{
    $dedicated = $service['mode'] === 'managed' || isset($service['addons']['dedicated_ips']);
    return [
        'product' => ['id' => $service['product'], 'name' => products()[$service['product']]['name']],
        'addons' => (object) $service['addons'],
        'ips' => [['address' => $dedicated ? str_replace('113.10', '113.77', $service['ip']) : $service['ip'], 'kind' => $dedicated ? 'dedicated' : 'shared']],
        'staff_url' => "https://panel.example.com/extensions/hosting/customers?customer={$service['customer_id']}",
    ] + array_diff_key($service, ['same' => 1, 'ready_on' => 1, 'ip' => 1]);
}

function change(string $id, string $action, array $input): array
{
    $service = find($id);
    $refuse = fn (string $code, string $message, string $owner = 'billing') => throw new Refusal(409, $code, $owner, $message);
    $now = $service['state'];
    if (!in_array($action, ['suspend', 'unsuspend', 'terminate', 'cancel-termination', 'change-plan'], true)) {
        throw new Refusal(404, 'not_found', 'billing', 'This address does not exist.');
    }
    if ($now === 'provisioning') {
        $refuse('service_not_ready', 'Deplo is still preparing this service.');
    }
    if ($action === 'terminate') {
        return match ($now) {
            'failed' => put(['state' => 'deleted', 'error' => null, 'deleted_at' => now()] + $service),
            'active', 'suspended' => put(['state' => 'closing', 'delete_after' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400)] + $service),
            default => $service,
        };
    }
    if ($now === 'failed') {
        $refuse('service_failed', 'The creation of this service failed.', 'provider');
    }
    if ($action === 'cancel-termination' && $now === 'closing') {
        return put(['state' => 'suspended', 'suspended_at' => now(), 'delete_after' => null] + $service);
    }
    if (in_array($now, ['closing', 'deleted'], true)) {
        $refuse('service_closed', 'This service is closed.');
    }
    if ($action === 'cancel-termination') {
        return $now === 'suspended' ? $service : $refuse('service_not_closing', 'This service is not closing.');
    }
    if ($action === 'suspend') {
        return $now === 'suspended' ? $service : put(['state' => 'suspended', 'suspended_at' => now()] + $service);
    }
    if ($action === 'unsuspend') {
        return $now === 'active' ? $service : put(['state' => 'active', 'suspended_at' => null] + $service);
    }
    $new = $input['product'] ?? $service['product'];
    $product = products()[$new] ?? throw new Refusal(422, 'product_not_found', 'provider', "The product $new does not exist.");
    if ([$product['mode'], $product['app']] !== [$service['mode'], $service['app']]) {
        $refuse('different_service_type', 'The new product is another kind of service. Sell it as a new order.');
    }
    if ($product['id'] === 'n8n-tiny') {
        $refuse('plan_too_small', 'The customer uses 8 GB of disk and n8n Tiny has 1 GB.');
    }
    return put(['product' => $product['id'], 'addons' => $input['addons'] ?? $service['addons']] + $service);
}

function loginLink(array $service): array
{
    if ($service['state'] === 'provisioning') {
        throw new Refusal(409, 'service_not_ready', 'billing', 'Deplo is still preparing this service.');
    }
    if (!in_array($service['state'], ['active', 'suspended'], true)) {
        throw new Refusal(409, 'service_closed', 'billing', 'This service is closed.');
    }
    return [200, ['url' => 'https://panel.example.com/login/link/one-time-token', 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 120)]];
}

function usage(array $service): array
{
    $month = fn (string $when, ?int $disk, int $traffic) => ['month' => gmdate('Y-m', strtotime($when)), 'disk_mb' => $disk, 'traffic_mb' => $traffic, 'cpu_millis' => null, 'memory_mb' => null];
    return [
        'order_id' => $service['order_id'], 'sold' => products()[$service['product']]['limits'],
        'current_month' => $month('now', 812, 5120), 'previous_month' => $month('first day of last month', null, 4210),
    ];
}

function usagePage(): array
{
    $live = array_values(array_filter(load()['services'], fn ($s) => in_array($s['state'], ['active', 'suspended'], true)));
    $from = (int) ($_GET['cursor'] ?? 0);
    return ['usage' => array_map('usage', array_slice($live, $from, 1)), 'next_cursor' => $from + 1 < count($live) ? (string) ($from + 1) : null];
}

function servicesOf(string $customer): array
{
    return array_map('view', array_values(array_filter(load()['services'], fn ($s) => $s['customer_id'] === $customer)));
}

function customer(string $id): array
{
    $customer = load()['customers'][$id] ?? throw new Refusal(404, 'customer_not_found', 'billing', "There is no customer $id.");
    return $customer + ['staff_url' => "https://panel.example.com/extensions/hosting/customers?customer=$id", 'services' => servicesOf($id)];
}

function updateCustomer(string $id, array $input): array
{
    $activated = customer($id)['activated'];
    if (isset($input['email']) && $activated) {
        throw new Refusal(409, 'customer_activated', 'billing', 'The customer already activated the account: the email cannot change.');
    }
    $state = load();
    $state['customers'][$id] = $input + $state['customers'][$id];
    save($state);
    return [200, customer($id)];
}

function activationLink(string $id): array
{
    if (customer($id)['activated']) {
        throw new Refusal(409, 'customer_activated', 'billing', 'The customer already activated the account.');
    }
    $by = load()['sent_by'];
    return [200, ['sent_by' => $by, 'url' => $by === 'billing' ? 'https://panel.example.com/activate/one-time-token' : null, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400)]];
}

/** Makes something happen in Deplo and calls the billing back, as Deplo does. */
function sendEvent(array $input): array
{
    if ($input['type'] === 'connection.test') {
        return deliver(['id' => 'evt_' . bin2hex(random_bytes(8)), 'type' => 'connection.test', 'created_at' => now()], false);
    }
    $service = load()['services'][$input['order_id']];
    $service = put(match ($input['type']) {
        'service.ready' => ready($service),
        'service.failed' => ['state' => 'failed', 'error' => ['code' => 'deploy_failed', 'message' => 'The app did not start.', 'owner' => 'provider']] + $service,
        'service.state_changed' => ['state' => $input['state']] + $service,
        'service.deleted' => ['state' => 'deleted', 'deleted_at' => now()] + $service,
        'service.address_changed' => ['ip' => '198.51.113.10'] + $service,
        default => $service,
    });
    $state = load();
    $event = ['id' => 'evt_' . bin2hex(random_bytes(8)), 'type' => $input['type'], 'created_at' => $input['created_at'] ?? now(), 'service' => view($service)];
    if ($input['type'] === 'service.ready') {
        $event['activation_url'] = $state['sent_by'] === 'billing' ? 'https://panel.example.com/activate/one-time-token' : null;
    }
    if ($input['type'] === 'service.usage_warning') {
        $event['warning'] = ['resource' => 'disk', 'used_mb' => 8500, 'sold_mb' => 10240];
    }
    return deliver($event, $input['only_build'] ?? false);
}

function deliver(array $event, bool $onlyBuild): array
{
    $body = json_encode($event);
    if ($onlyBuild) {
        return ['body' => $body];
    }
    $t = time();
    $http = curl_init(getenv('CALLBACK_URL'));
    curl_setopt_array($http, [
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-Deplo-Signature: t=$t,v1=" . hash_hmac('sha256', "$t.$body", getenv('DEPLO_CALLBACK_SECRET'))],
    ]);
    curl_exec($http);
    return ['body' => $body, 'status' => curl_getinfo($http, CURLINFO_RESPONSE_CODE)];
}
