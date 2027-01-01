<?php
// Every way Deplo can say no, or say nothing.

/** Every error of tests/contract.json: status, code, owner, and where it can come. */
const ERRORS = [
    [400, 'invalid_request', 'billing'], [401, 'invalid_key', 'billing'], [403, 'ip_not_allowed', 'provider'], [403, 'staff_account', 'provider'],
    [404, 'service_not_found', 'billing'], [404, 'not_found', 'billing'], [409, 'order_conflict', 'billing'], [409, 'email_in_use', 'provider'],
    [409, 'different_service_type', 'billing'], [409, 'plan_too_small', 'billing'], [409, 'service_not_ready', 'billing'], [409, 'service_failed', 'provider'],
    [409, 'service_closed', 'billing'], [409, 'service_not_closing', 'billing'], [409, 'suspended_by_staff', 'provider'], [409, 'app_in_another_team', 'provider'],
    [409, 'service_moving', 'provider'], [409, 'customer_activated', 'billing'], [409, 'customer_shared', 'provider'], [409, 'customer_no_access', 'provider'],
    [413, 'invalid_request', 'billing'], [422, 'product_not_found', 'provider'], [422, 'addon_not_available', 'provider'], [422, 'invalid_value', 'billing'],
    [429, 'rate_limited', 'billing'], [502, 'unavailable', 'deplo'], [503, 'no_capacity', 'provider'], [503, 'server_unreachable', 'provider'],
    [503, 'unavailable', 'provider'], [503, 'unavailable', 'deplo'], [504, 'unavailable', 'deplo'],
];
const HINTS = ['billing' => 'Fix it in WHMCS', 'provider' => 'Fix it in Deplo', 'deplo' => 'Try again later'];
const BUTTONS = ['Create', 'Suspend', 'Unsuspend', 'Terminate', 'Change Package', 'Cancel the closure', 'Resend activation link'];

test('every error of the contract, on every command', 'fault', function () {
    $service = active();
    foreach (ERRORS as [$status, $code, $owner]) {
        foreach (BUTTONS as $button) {
            answers(refusal($status, $code, $owner, "Reason $code."));
            same("Reason $code. " . HINTS[$owner] . '.', press($service, $button), "$button, $status $code");
            same('Active', status($service), 'nothing changed');
        }
    }
});

test('every error of the contract, in the pages', 'fault', function () {
    $service = active();
    $never = ['Reason', 'WHMCS', 'Deplo'];
    foreach (ERRORS as [$status, $code, $owner]) {
        answers(refusal($status, $code, $owner, "Reason $code."));
        has("Reason $code. " . HINTS[$owner], Pages::adminService($service), 'staff');
        answers(refusal($status, $code, $owner, "Reason $code."));
        $box = box($service);
        has('We cannot show the state', $box, 'customer');
        answers(refusal($status, $code, $owner, "Reason $code."));
        $login = Pages::login($service)[1];
        has(['service_not_ready' => 'still being prepared', 'service_closed' => 'is closed'][$code] ?? 'We cannot open your panel', $login, "login, $code");
        foreach ($never as $word) {
            same(false, str_contains($box . $login, $word), "the customer does not read the reason of $code");
        }
    }
});

test('each refusal of Deplo reaches the staff with who has to act', 'fake', function () {
    $service = active();
    Shop::editService($service, ['packageid' => Shop::product('wordpress')]);
    has('already exists with other data', press($service, 'Create'), '409 same order, other data');
    has('another kind of service', press($service, 'Change Package'), '409 other type');
    $refused = function (array $with): string {
        $order = order($with);
        Shop::pay($order->invoice);
        same('Pending', status($order->service), 'waits');
        return queue($order->service)['CreateAccount'];
    };
    has('The product gone does not exist', $refused(['product' => 'gone']), '422');
    has('Fix it in Deplo', $refused(['product' => 'gone']), 'the provider acts');
    has('does not sell the extra', $refused(['options' => ['deplo_apps' => 2]]), '422 extra');
    has('No server has room', $refused(['product' => 'n8n-full']), '503');
    has('no service for order', press(order()->service, 'Suspend'), '404');
    server(['password' => 'wrong']);
    has('not valid', press($service, 'Suspend'), '401');
});

test('too many requests: waits as told, then goes on', 'fault', function () {
    $busy = refusal(429, 'rate_limited', 'billing', 'Too many requests.', ['Retry-After' => '1']);
    answers($busy, $busy, $busy, $busy);
    $from = microtime(true);
    $service = active();
    same(true, microtime(true) - $from >= 4, 'waited');
    answers(refusal(503, 'unavailable', 'deplo', 'Deplo is still working on this service.', ['Retry-After' => '1']));
    same('success', press($service, 'Suspend'), 'Deplo was busy with the service');
    answers(refusal(429, 'rate_limited', 'billing', 'Too many requests.', ['Retry-After' => '3600']));
    $from = microtime(true);
    has('Too many requests', press($service, 'Suspend'), 'a long wait is not worth it');
    same(true, microtime(true) - $from < 2, 'did not wait');
});

test('the cron does not wait for a busy Deplo more than a minute in all', 'fault', function () {
    $service = active();
    $waited = new ReflectionProperty(Deplo\Whmcs\Client::class, 'waited');
    $waited->setValue(null, 59);
    answers(refusal(503, 'unavailable', 'deplo', 'Deplo is busy.', ['Retry-After' => '2']));
    $from = microtime(true);
    has('Deplo is busy', press($service, 'Suspend'), 'it goes on with the next one');
    $waited->setValue(null, 0);
    same(true, microtime(true) - $from < 2, 'without waiting');
});

test('a module copied by half does not stop the shop', 'fake', function () {
    $folder = sys_get_temp_dir() . '/half' . bin2hex(random_bytes(4));
    mkdir("$folder/lib", recursive: true);
    copy('/whmcs/modules/servers/deplo/hooks.php', "$folder/hooks.php");
    $run = fn () => shell_exec('php -d display_errors=0 -r ' . escapeshellarg('const WHMCS = true; $hooks = []; function add_hook($name, $order, $do) { $GLOBALS["hooks"][$name] = $do; } function logActivity() { echo "."; }
        require "' . $folder . '/hooks.php"; foreach ($hooks as $do) { $do(["userid" => 1, "orderid" => 1]); } echo "alive";') . ' 2>/dev/null');
    same('....alive', $run(), 'without files');
    file_put_contents("$folder/lib/DeploError.php", '<?php class {');
    same('....alive', $run(), 'with a broken one');
});

test('answers that are not the API', 'fault', function () {
    $service = active();
    foreach ([[200, '<html>Welcome</html>'], [200, ''], [202, '{"status":"Accepted"}'], [302, ''], [200, '"text"'], [200, 'null'], [404, '<html>Not found</html>']] as [$status, $body]) {
        answers(['status' => $status, 'body' => $body]);
        has("cannot read (HTTP $status)", press($service, 'Suspend'), "$status $body");
    }
    foreach ([502, 504] as $status) {
        answers(['status' => $status, 'body' => '<html>Bad gateway</html>']);
        has("could not answer (HTTP $status)", press($service, 'Suspend'), (string) $status);
    }
    answers(['status' => 503, 'body' => '{"error":"The extension is paused: try again later"}']);
    has('The extension is paused', press($service, 'Suspend'), 'the short errors of Deplo');
});

test('a server that repeats the key does not leak it', 'fault', function () {
    $service = active();
    answers(['status' => 400, 'body' => '{"error":{"code":"x","message":"Bad header {authorization}","owner":"deplo"}}']);
    has('Bad header Bearer [hidden]', press($service, 'Suspend'), 'message');
});

test('Deplo does not answer', 'fault', function () {
    $service = active();
    server(['port' => 9]);
    foreach (array_diff(BUTTONS, ['Cancel the closure']) as $button) {
        has('Deplo does not answer', press($service, $button), $button);
    }
    has('Deplo does not answer', testConnection(['port' => 9])['error'], 'the test of the connection');
    has('try again', Pages::login($service)[1], 'login, in the words of the customer');
    has('try again', box($service), 'client area');
    has('Deplo does not answer', Pages::adminService($service), 'staff page');
    days(1);
    has('usage', notes()[0], 'the daily job goes on, and leaves a trace');
    same('Active', status($service), 'nothing changed');
});

test('Deplo is slow: the module gives up and the order can be repeated', 'fault', function () {
    answers(['status' => 200, 'body' => '{}', 'delay_ms' => 17_000]);
    $order = order();
    Shop::pay($order->invoice);
    has('took too long', queue($order->service)['CreateAccount'], 'message');
    same('success', press($order->service, 'Create'), 'repeated');
    same([], queue($order->service), 'nothing left for the staff');
    $from = microtime(true);
    answers(['status' => 200, 'body' => '{}', 'delay_ms' => 7000]);
    page($order->service);
    same(true, microtime(true) - $from < 6, 'a page never waits that long');
});

test('what other billings can ask, and WHMCS does not', 'any', function () {
    $service = active();
    $userId = row($service)['userid'];
    $customer = "/customers/$userId";
    $api = new Deplo\Whmcs\Client(Module::params($service, 'test'));
    same((string) $service, $api->call('test', 'services', 'GET', "/services?customer_id=$userId")['services'][0]['order_id'], 'services of a customer');
    same((string) $service, $api->call('test', 'order_id', 'GET', "/services/$service/usage")['order_id'], 'usage of a service');
    same([], $api->call('test', 'services', 'GET', '/services?customer_id=nobody')['services'], 'unknown customer');
    same('Mario Bianchi', $api->call('test', 'name', 'PATCH', $customer, ['name' => 'Mario Bianchi', 'locale' => 'fr'])['name'], 'new name');
    $read = $api->call('test', 'name', 'GET', $customer);
    same(['Mario Bianchi', 'fr', (string) $service], [$read['name'], $read['locale'], $read['services'][0]['order_id']], 'customer');
    same('success', press($service, 'Terminate'), 'closed');
});
