<?php

test('describes itself and its settings', 'any', function () {
    same('1.1', deplo_MetaData()['APIVersion'], 'API version');
    same(true, deplo_MetaData()['RequiresServer'], 'needs a server');
    $options = deplo_ConfigOptions();
    same(1, count($options), 'one setting');
    same('deplo_ProductLoader', reset($options)['Loader'], 'read from Deplo');
    same(['Resend activation link' => 'ResendActivationLink', 'Cancel the closure' => 'CancelTermination'], deplo_AdminCustomButtonArray(), 'staff buttons');
});

test('test connection works', 'any', function () {
    same(['success' => true, 'error' => ''], whmcs('TestConnection'), 'result');
});

test('test connection explains a wrong key', 'fake', function () {
    $result = whmcs('TestConnection', null, ['serverpassword' => 'wrong']);
    same(false, $result['success'], 'refused');
    has('This key is not valid', $result['error'], 'message');
});

test('test connection asks for the callback secret', 'any', function () {
    $result = whmcs('TestConnection', null, ['serveraccesshash' => '']);
    same(false, $result['success'], 'not ready');
    has('Access Hash', $result['error'], 'message');
});

test('the key never travels without SSL', 'any', function () {
    $result = whmcs('TestConnection', null, ['serverhostname' => 'panel.example.com', 'serversecure' => false]);
    same(false, $result['success'], 'refused');
    has('Secure', $result['error'], 'message');
});

test('a port typed in the hostname wins', 'any', function () {
    global $connection;
    $port = $connection['serverport'] ?: ($connection['serversecure'] ? '443' : '80');
    $result = whmcs('TestConnection', null, ['serverhostname' => $connection['serverhostname'] . ":$port", 'serverport' => '9']);
    same(true, $result['success'], 'reached');
});

test('product menu', 'any', function () {
    global $products, $real;
    $menu = whmcs('ProductLoader');
    same(true, isset($menu[$products['small']]), 'the product is there');
    $real || same('n8n Small', $menu['n8n-small'], 'with its name');
});

test('product menu says when Deplo refuses', 'fake', function () {
    try {
        whmcs('ProductLoader', null, ['serverpassword' => 'wrong']);
    } catch (Exception $e) {
        return has('This key is not valid', $e->getMessage(), 'message');
    }
    throw new Exception('no error');
});

test('a whole life: create, enter, suspend, reactivate, change plan, close', 'any', function () {
    global $products, $real;
    $real || fake('set', ['ready_after' => 1]);
    $service = order();
    createAndWait($service);
    same('success', whmcs('CreateAccount', $service), 'creating again does no damage');

    $link = whmcs('ServiceSingleSignOn', $service);
    same(true, $link['success'], 'login link');
    has('https://', $link['redirectTo'], 'login link address');

    foreach (['SuspendAccount', 'SuspendAccount', 'UnsuspendAccount', 'UnsuspendAccount'] as $function) {
        same('success', whmcs($function, $service), $function);
    }
    $service['product'] = $products['large'];
    same('success', whmcs('ChangePackage', $service), 'plan changed');
    $real || same('n8n Large', deplo_state($service)['product']['name'], 'the plan in Deplo');

    same(null, whmcs('UsageUpdate'), 'usage');
    same(true, row($service)['lastupdate'] !== null, 'usage saved');

    same('success', whmcs('TerminateAccount', $service), 'closed');
    same('success', whmcs('TerminateAccount', $service), 'closing again does no damage');
    $service['product'] = $products['small'];
    has('closed', whmcs('CreateAccount', $service), 'a closed order is not created again');

    foreach ([1, 2] as $time) {
        same('success', whmcs('CancelTermination', $service), "closure cancelled, time $time");
        same('Suspended', row($service)['domainstatus'], 'suspended again');
    }
    same('success', whmcs('UnsuspendAccount', $service), 'and it starts');
    has('not closing', whmcs('CancelTermination', $service), 'nothing to cancel');
    same('Active', row($service)['domainstatus'], 'WHMCS did not change');
    same('success', whmcs('TerminateAccount', $service), 'closed for good');
});

function createAndWait(array $service): void
{
    for ($i = 0; $i < 60 && ($result = whmcs('CreateAccount', $service)) !== 'success' && str_contains($result, 'preparing'); $i++) {
        sleep(1);
    }
    same('success', $result, 'created');
}

test('live: the callback of Deplo activates the order', 'live', function () {
    global $products;
    $service = order();
    $result = whmcs('CreateAccount', $service);
    $result === 'success' || has('preparing', $result, 'created or in preparation');
    try {
        for ($i = 0; $i < 600 && !array_filter(logged('module'), fn ($entry) => $entry['action'] === 'Callback service.ready'); $i++) {
            sleep(1);
        }
        same('Active', row($service)['domainstatus'], 'active by itself');
        $larger = ['product' => $products['large'], 'options' => ['deplo_dedicated_ips' => '1']] + $service;
        same('success', whmcs('ChangePackage', $larger), 'a dedicated IP');
        for ($i = 0; $i < 180 && !row($service)['dedicatedip']; $i++) {
            sleep(1);
        }
        same(true, (bool) filter_var(row($service)['dedicatedip'], FILTER_VALIDATE_IP), 'its address arrives by itself');
    } finally {
        same('success', whmcs('TerminateAccount', $service), 'closed');
    }
});

test('what other billings can ask, and WHMCS does not', 'any', function () {
    global $connection;
    $service = order();
    createAndWait($service);
    $id = (string) $service['id'];
    $customer = "/customers/{$service['userid']}";
    $api = new Deplo\Whmcs\Client($connection);
    same($id, $api->call('test', 'services', 'GET', "/services?customer_id={$service['userid']}")['services'][0]['order_id'], 'services of a customer');
    same($id, $api->call('test', 'order_id', 'GET', "/services/$id/usage")['order_id'], 'usage of a service');
    same([], $api->call('test', 'services', 'GET', '/services?customer_id=nobody')['services'], 'unknown customer');
    same('Mario Bianchi', $api->call('test', 'name', 'PATCH', $customer, ['name' => 'Mario Bianchi', 'locale' => 'fr'])['name'], 'new name');
    $read = $api->call('test', 'name', 'GET', $customer);
    same(['Mario Bianchi', 'fr', $id], [$read['name'], $read['locale'], $read['services'][0]['order_id']], 'customer');
    same('success', whmcs('TerminateAccount', $service), 'closed');
});

function deplo_state(array $service): array
{
    foreach (array_reverse(logged('module')) as $entry) {
        $body = json_decode(substr($entry['responseData'], strpos($entry['responseData'], "\n") + 1), true);
        if (isset($body['state']) && $body['order_id'] === (string) $service['id']) {
            return $body;
        }
    }
    throw new Exception('Deplo was never asked about this service');
}

function lastRequest(string $action): array
{
    foreach (array_reverse(logged('module')) as $entry) {
        if ($entry['action'] === $action) {
            return json_decode(substr($entry['requestString'], strpos($entry['requestString'], "\n") + 1), true) ?? [];
        }
    }
    throw new Exception("no $action in the module log");
}

test('create sends only number, name, email and language of the customer', 'fake', function () {
    $service = order(['domain' => 'flows.example.com', 'options' => ['deplo_memory_mb' => '1024', 'deplo_dedicated_ips' => 0, 'deplo_disk_gb' => '', 'Support level' => 'Gold']]);
    same('success', whmcs('CreateAccount', $service), 'created');
    $id = (string) $service['id'];
    same([
        'order_id' => $id, 'product' => 'n8n-small',
        'customer' => ['id' => (string) $service['userid'], 'name' => 'Mario Rossi', 'locale' => 'it', 'email' => "mario.$id@example.com"],
        'addons' => ['memory_mb' => 1024], 'domain' => 'flows.example.com',
    ], json_decode(preg_replace('~^.*\n~', '', logged('module')[0]['requestString']), true), 'request');
});

test('create leaves out an unknown language', 'fake', function () {
    $service = order();
    $service['client']['language'] = 'turkish';
    same('success', whmcs('CreateAccount', $service), 'created');
    same(false, str_contains(logged('module')[0]['requestString'], 'locale'), 'no language');
});

test('an extra that is not a number is refused before calling Deplo', 'fake', function () {
    has('deplo_memory_mb', whmcs('CreateAccount', order(['options' => ['deplo_memory_mb' => 'lots']])), 'message');
    same([], logged('module'), 'no call');
});

test('a product addon is refused, so it cannot touch its parent service', 'fake', function () {
    $service = order();
    same('success', whmcs('CreateAccount', $service), 'created');
    has('addon', whmcs('TerminateAccount', $service, ['addonId' => 4]), 'message');
    same('active', deplo_state($service)['state'], 'the parent still works');
});

test('still preparing: the callback activates the service later', 'fake', function () {
    fake('set', ['ready_after' => 600]);
    $service = order(['options' => ['deplo_dedicated_ips' => 1]]);
    $service['client']['language'] = 'english';
    has('preparing', whmcs('CreateAccount', $service), 'message');
    same('Pending', row($service)['domainstatus'], 'waits');
    has('being prepared', whmcs('ServiceSingleSignOn', $service)['errorMsg'], 'the customer knows');
    same(200, happens('service.ready', $service)['status'], 'callback');
    same('Active', row($service)['domainstatus'], 'active');
    same('203.0.113.77', row($service)['dedicatedip'], 'its IP');
    same([], logged('email'), 'Deplo sends the activation link, not WHMCS');
    same('success', whmcs('CreateAccount', $service), 'creating again');
});

test('a creation that fails', 'fake', function () {
    fake('set', ['ready_after' => 600]);
    $service = order();
    whmcs('CreateAccount', $service);
    same(200, happens('service.failed', $service)['status'], 'callback');
    same('Pending', row($service)['domainstatus'], 'not active');
    has('The app did not start.', logged('activity')[0]['message'], 'staff can read why');
    has('The app did not start.', implode(whmcs('AdminServicesTabFields', $service)), 'and in the service page');
    fake('set', ['ready_after' => 0]);
    same('success', whmcs('CreateAccount', $service), 'Create tries again');
});

test('a creation that fails at once says why and how to go on', 'fault', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    $failed = ['state' => 'failed', 'error' => ['code' => 'deploy_failed', 'message' => 'The app did not start.', 'owner' => 'provider']] + deplo_state($service);
    fake('set', ['answers' => [['status' => 202, 'body' => json_encode($failed)]]]);
    same('Deplo could not create this service: The app did not start. Run Create again to retry.', whmcs('CreateAccount', $service), 'message');
});

test('managed is ready at once', 'fake', function () {
    $service = order(['product' => 'managed-s']);
    same('success', whmcs('CreateAccount', $service), 'created');
    same('203.0.113.77', row($service)['dedicatedip'], 'its IP');
});

test('each refusal of Deplo reaches the staff with who has to act', 'fake', function () {
    $service = order();
    same('success', whmcs('CreateAccount', $service), 'created');
    $other = ['product' => 'wordpress'] + $service;
    has('already exists with other data', whmcs('CreateAccount', $other), '409 same order, other data');
    has('another kind of service', whmcs('ChangePackage', $other), '409 other type');
    has('uses 8 GB', whmcs('ChangePackage', ['product' => 'n8n-tiny'] + $service), '409 too small');
    $missing = whmcs('CreateAccount', order(['product' => 'gone']));
    has('The product gone does not exist', $missing, '422');
    has('Fix it in Deplo', $missing, 'the provider acts');
    has('does not sell the extra', whmcs('CreateAccount', order(['options' => ['deplo_apps' => 2]])), '422 extra');
    has('no service for order', whmcs('SuspendAccount', order()), '404');
    has('not valid', whmcs('SuspendAccount', $service, ['serverpassword' => 'wrong']), '401');
    has('Choose the Deplo product', whmcs('CreateAccount', order(['product' => ''])), 'no product chosen');
    has('email', whmcs('CreateAccount', order(['client' => ['firstname' => 'Mario', 'lastname' => '', 'email' => '', 'language' => '']])), '400');
});

test('errors of every group', 'fault', function () {
    $service = order();
    foreach ([[400, 'billing', 'Fix it in WHMCS'], [401, 'billing', 'Fix it in WHMCS'], [403, 'provider', 'Fix it in Deplo'], [404, 'billing', 'Fix it in WHMCS'],
        [409, 'provider', 'Fix it in Deplo'], [422, 'billing', 'Fix it in WHMCS'], [503, 'provider', 'Fix it in Deplo'], [503, 'deplo', 'Try again later']] as [$status, $owner, $hint]) {
        fake('set', ['answers' => [['status' => $status, 'body' => json_encode(['error' => ['code' => 'some_new_code', 'message' => "Reason $status.", 'owner' => $owner]])]]]);
        same("Reason $status. $hint.", whmcs('SuspendAccount', $service), (string) $status);
    }
});

test('too many requests: waits as told, then goes on', 'fault', function () {
    $service = order();
    $busy = ['status' => 429, 'headers' => ['Retry-After' => '1'], 'body' => '{"error":{"code":"rate_limited","message":"Too many requests.","owner":"billing"}}'];
    fake('set', ['answers' => [$busy, $busy]]);
    $from = microtime(true);
    same('success', whmcs('CreateAccount', $service), 'created');
    same(true, microtime(true) - $from >= 2, 'waited');
    $working = ['status' => 503, 'headers' => ['Retry-After' => '1'], 'body' => '{"error":{"code":"unavailable","message":"Deplo is still working on this service.","owner":"deplo"}}'];
    fake('set', ['answers' => [$working]]);
    same('success', whmcs('SuspendAccount', $service), 'Deplo was busy with the service');
    fake('set', ['answers' => [['headers' => ['Retry-After' => '3600']] + $busy]]);
    $from = microtime(true);
    has('Too many requests', whmcs('SuspendAccount', $service), 'a long wait is not worth it');
    same(true, microtime(true) - $from < 2, 'did not wait');
});

test('answers that are not the API', 'fault', function () {
    $service = order();
    foreach ([[200, '<html>Welcome</html>'], [200, ''], [202, '{"status":"Accepted"}'], [302, ''], [200, '"text"']] as [$status, $body]) {
        fake('set', ['answers' => [['status' => $status, 'body' => $body]]]);
        has("cannot read (HTTP $status)", whmcs('SuspendAccount', $service), "$status $body");
    }
    foreach ([502, 504] as $status) {
        fake('set', ['answers' => [['status' => $status, 'body' => '<html>Bad gateway</html>']]]);
        has("could not answer (HTTP $status)", whmcs('SuspendAccount', $service), (string) $status);
    }
    fake('set', ['answers' => [['status' => 503, 'body' => '{"error":"The extension is paused: try again later"}']]]);
    has('The extension is paused', whmcs('SuspendAccount', $service), 'the short errors of Deplo');
});

test('a server that repeats the key does not leak it', 'fault', function () {
    $service = order();
    fake('set', ['answers' => [['status' => 400, 'body' => '{"error":{"code":"x","message":"Bad header {authorization}","owner":"deplo"}}']]]);
    has('Bad header Bearer [hidden]', whmcs('SuspendAccount', $service), 'message');
});

test('Deplo does not answer', 'fault', function () {
    $service = order();
    $service['client']['language'] = 'english';
    $down = ['serverport' => '9'];
    foreach (['CreateAccount', 'SuspendAccount', 'UnsuspendAccount', 'TerminateAccount', 'ChangePackage', 'ResendActivationLink'] as $function) {
        has('Deplo does not answer', whmcs($function, $service, $down), $function);
    }
    has('Deplo does not answer', whmcs('TestConnection', null, $down)['error'], 'TestConnection');
    same(false, whmcs('ServiceSingleSignOn', $service, $down)['success'], 'login');
    has('try again', whmcs('ServiceSingleSignOn', $service, $down)['errorMsg'], 'login, in the words of the customer');
    has('try again', whmcs('ClientArea', $service, $down)['vars']['deplo_message'], 'client area');
    has('Deplo does not answer', implode(whmcs('AdminServicesTabFields', $service, $down)), 'staff page');
    same(null, whmcs('UsageUpdate', null, $down), 'the daily job goes on');
    has('usage', logged('activity')[0]['message'], 'and leaves a trace');
    same('Pending', row($service)['domainstatus'], 'nothing changed');
});

test('Deplo is slow: the module gives up and the order can be repeated', 'fault', function () {
    $service = order();
    fake('set', ['answers' => [['status' => 200, 'body' => '{}', 'delay_ms' => 17_000]]]);
    has('took too long', whmcs('CreateAccount', $service), 'message');
    same('success', whmcs('CreateAccount', $service), 'repeated');
    $from = microtime(true);
    fake('set', ['answers' => [['status' => 200, 'body' => '{}', 'delay_ms' => 7000]]]);
    whmcs('ClientArea', $service);
    same(true, microtime(true) - $from < 6, 'a page never waits that long');
});

test('Deplo gets slow after accepting the order', 'fault', function () {
    fake('set', ['ready_after' => 600]);
    $service = order();
    whmcs('CreateAccount', $service);
    $body = json_encode(deplo_state($service));
    fake('set', ['answers' => [['status' => 202, 'body' => $body], ['status' => 503, 'body' => 'x']]]);
    has('preparing', whmcs('CreateAccount', $service), 'the order went through');
});

test('suspension brings the link to pay', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    same('success', whmcs('SuspendAccount', $service), 'suspended');
    same(['pay_url' => 'https://billing.example.com/clientarea.php?action=invoices'], lastRequest('SuspendAccount'), 'link');
});

test('adding a dedicated IP updates it in WHMCS, removing it clears it', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    same('', row($service)['dedicatedip'], 'shared at first');
    same('success', whmcs('ChangePackage', ['options' => ['deplo_dedicated_ips' => '1']] + $service), 'added');
    same('203.0.113.77', row($service)['dedicatedip'], 'dedicated');
    same('success', whmcs('ChangePackage', $service), 'removed');
    same('', row($service)['dedicatedip'], 'shared again');
});

test('client area', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    $page = whmcs('ClientArea', $service);
    same('clientarea', $page['templatefile'], 'template');
    same(['Attivo', "https://n8n-{$service['id']}.apps.example.com", '203.0.113.10', true, ''], [
        $page['vars']['deplo_state'], $page['vars']['deplo_url'], $page['vars']['deplo_ips'], $page['vars']['deplo_can_enter'], $page['vars']['deplo_message'],
    ], 'values');
    $html = stub_smarty('/whmcs/modules/servers/deplo/clientarea.tpl', $page['vars']);
    foreach (['Attivo', "href=\"https://n8n-{$service['id']}.apps.example.com\"", '203.0.113.10', "&amp;id={$service['id']}&amp;dosinglesignon=1", 'Apri il tuo pannello'] as $part) {
        has($part, $html, 'the page');
    }
    $html = stub_smarty('/whmcs/modules/servers/deplo/clientarea.tpl', ['deplo_state' => '<b>x</b>'] + $page['vars']);
    same(false, str_contains($html, '<b>'), 'nothing from Deplo is read as HTML');
    whmcs('TerminateAccount', $service);
    $page = whmcs('ClientArea', $service);
    same(false, $page['vars']['deplo_can_enter'], 'nothing to enter once closed');
    same(false, str_contains(stub_smarty('/whmcs/modules/servers/deplo/clientarea.tpl', $page['vars']), 'dosinglesignon'), 'no button either');
});

test('the customer reads six languages, and English for the others', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    $seen = [];
    foreach (['english', 'italian', 'spanish', 'german', 'french', 'portuguese-br'] as $language) {
        $service['client']['language'] = $language;
        $vars = whmcs('ClientArea', $service)['vars'];
        $down = whmcs('ServiceSingleSignOn', $service, ['serverport' => '9'])['errorMsg'];
        foreach ([...$vars['deplo_text'], $vars['deplo_state'], $down] as $i => $text) {
            same(true, is_string($text) && $text !== '', "$language $i");
        }
        $seen[] = $vars['deplo_text']['open'] . $down;
    }
    same(6, count(array_unique($seen)), 'all different');
    $service['client']['language'] = 'turkish';
    same('Open your panel', whmcs('ClientArea', $service)['vars']['deplo_text']['open'], 'English');
    $keys = array_map(fn ($texts) => array_keys($texts), Deplo\Whmcs\Texts::ALL);
    same(1, count(array_unique(array_map('json_encode', $keys))), 'the same texts in every language');
});

test('a client without a language has the one of the site', 'fake', function () {
    file_put_contents(getenv('WHMCS_LANGUAGE_FILE'), 'italian');
    try {
        $service = order();
        $service['client']['language'] = '';
        whmcs('CreateAccount', $service);
        same('it', lastRequest('CreateAccount')['customer']['locale'], 'in Deplo');
        same('Apri il tuo pannello', whmcs('ClientArea', $service)['vars']['deplo_text']['open'], 'in WHMCS');
    } finally {
        unlink(getenv('WHMCS_LANGUAGE_FILE'));
    }
});

test('a client edited in WHMCS: name and language reach Deplo', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    clientEdit($service, ['firstname' => 'Maria', 'language' => 'french']);
    same(['name' => 'Maria Rossi', 'locale' => 'fr'], lastRequest('ClientEdit'), 'request, without the email');
    clientEdit($service, ['language' => '']);
    same(['name' => 'Mario Rossi'], lastRequest('ClientEdit'), 'no language chosen');
    same([], logged('activity'), 'nothing to tell the staff');
});

test('a client edited in WHMCS: the email only when it changes', 'fake', function () {
    global $connection;
    $service = order();
    whmcs('CreateAccount', $service);
    $read = fn () => (new Deplo\Whmcs\Client($connection))->call('test', 'name', 'GET', "/customers/{$service['userid']}");
    clientEdit($service, ['email' => 'new@example.com']);
    same('new@example.com', $read()['email'], 'before the activation');
    $state = ['customers' => [$service['userid'] => ['activated' => true] + array_diff_key($read(), ['services' => 1, 'staff_url' => 1])]];
    fake('set', $state);
    clientEdit($service, ['email' => 'late@example.com', 'firstname' => 'Maria']);
    same(['Maria Rossi', 'new@example.com'], [$read()['name'], $read()['email']], 'after it: the name goes on, the email stays');
    same([], logged('activity'), 'not a problem for the staff');
    has('customer_activated', json_encode(logged('module')), 'only in the module log');
});

test('a client edited in WHMCS: one Deplo is off, the other is updated', 'fake', function () {
    $off = order(['server' => 9]);
    $service = order(['userid' => $off['userid']]);
    order(['userid' => $off['userid']]);
    whmcs('CreateAccount', $service);
    $before = count(logged('module'));
    $from = microtime(true);
    clientEdit($service, ['firstname' => 'Maria']);
    same(true, microtime(true) - $from < 6, 'the save does not wait');
    same(2, count(logged('module')) - $before, 'one call for each Deplo');
    same(1, count(logged('activity')), 'the staff know');
    has('Deplo does not answer', logged('activity')[0]['message'], 'why');
    same('Maria Rossi', lastRequest('ClientEdit')['name'], 'the other one');
});

test('a client edited in WHMCS: nobody waits, no Deplo no call', 'fault', function () {
    clientEdit(order(['server' => 10]), ['firstname' => 'Maria']);
    clientEdit(order(), ['firstname' => 'Maria']);
    same([], logged('activity'), 'a customer Deplo does not know yet is fine');
    same(1, count(logged('module')), 'only the Deplo service made a call');
    $service = order();
    whmcs('CreateAccount', $service);
    fake('set', ['answers' => [['status' => 429, 'headers' => ['Retry-After' => '9'], 'body' => '{"error":{"code":"rate_limited","message":"Too many requests.","owner":"billing"}}']]]);
    $from = microtime(true);
    clientEdit($service, ['firstname' => 'Maria']);
    fake('set', ['answers' => [['status' => 200, 'body' => '{}', 'delay_ms' => 7000]]]);
    clientEdit($service, ['firstname' => 'Maria']);
    same(true, microtime(true) - $from < 6, 'busy or slow');
});

test('staff page', 'fake', function () {
    $service = order();
    $service['client']['firstname'] = '<b>Mario';
    whmcs('CreateAccount', $service);
    $fields = whmcs('AdminServicesTabFields', $service);
    same(['State', 'Address', 'IP addresses', 'Team', 'App', 'Customer in Deplo'], array_keys($fields), 'fields');
    same('&lt;b&gt;Mario Rossi apps', $fields['Team'], 'escaped');
    has('href="https://panel.example.com/extensions/hosting/customers?customer=', $fields['Customer in Deplo'], 'link');
});

test('resend the activation link, sent by Deplo', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    same('success', whmcs('ResendActivationLink', $service), 'result');
    same([], logged('email'), 'no email from WHMCS');
});

test('resend the activation link, sent by WHMCS', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = order();
    whmcs('CreateAccount', $service);
    same('success', whmcs('ResendActivationLink', $service), 'result');
    $email = logged('email')[0];
    same('Scegli la tua password', $email['customsubject'], 'in the language of the customer');
    same([$service['id'], 'https://panel.example.com/activate/one-time-token'], [$email['id'], $email['customvars']['deplo_activation_url']], 'email');
    same(false, str_contains(json_encode(logged('module')), 'one-time-token'), 'the link is not in the log');
    has('<a href="https://panel.example.com/activate/one-time-token">', $email['sent'], 'what the customer receives');
    touch(getenv('WHMCS_MAIL_BROKEN_FLAG'));
    $result = whmcs('ResendActivationLink', $service);
    unlink(getenv('WHMCS_MAIL_BROKEN_FLAG'));
    has('could not send', $result, 'says so when the email does not leave');
});

test('login link is not in the log', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    same('https://panel.example.com/login/link/one-time-token', whmcs('ServiceSingleSignOn', $service)['redirectTo'], 'link');
    same(false, str_contains(json_encode(logged('module')), 'one-time-token'), 'hidden');
});

test('daily usage, page after page, only on this server', 'fake', function () {
    $mine = [order(), order(['product' => 'n8n-large'])];
    foreach ($mine as $service) {
        whmcs('CreateAccount', $service);
    }
    $elsewhere = order(['server' => 9]);
    whmcs('CreateAccount', $elsewhere);
    whmcs('UsageUpdate');
    same([812, 10240, 5120, 0], array_values(array_intersect_key(row($mine[0]), ['diskusage' => 1, 'disklimit' => 1, 'bwusage' => 1, 'bwlimit' => 1])), 'first');
    same(40960, row($mine[1])['disklimit'], 'second');
    same(null, row($elsewhere)['lastupdate'], 'other servers untouched');
});

test('callback: wrong, missing, old or foreign signature', 'fake', function () {
    fake('set', ['ready_after' => 600]);
    $service = order();
    whmcs('CreateAccount', $service);
    $body = happens('service.ready', $service, ['only_build' => true])['body'];
    $now = time();
    same(401, callback($body, '')[0], 'missing');
    same(401, callback($body, 'nonsense')[0], 'nonsense');
    same(401, callback($body, "t=$now,v1=" . str_repeat('0', 64))[0], 'wrong');
    same(401, callback($body, null, $now, 'guess')[0], 'another secret');
    same(401, callback($body, null, $now - 301)[0], 'old');
    same(401, callback($body, null, $now + 360)[0], 'from the future');
    $signature = "t=$now,v1=" . hash_hmac('sha256', "$now.$body", getenv('DEPLO_CALLBACK_SECRET'));
    same(401, callback(str_replace('evt_', 'evt_x', $body), $signature)[0], 'changed on the way');
    same(200, callback($body, null, $now, 'another-deplo-of-the-same-whmcs-43-letters_')[0], 'another Deplo of this WHMCS');
    same('Pending', row($service)['domainstatus'], 'nothing happened');
    same(200, callback($body)[0], 'the right one');
    same('Active', row($service)['domainstatus'], 'active');
});

test('callback: WHMCS 9.1 keeps the secret encrypted', 'fake', function () {
    global $db;
    fake('set', ['ready_after' => 600]);
    $service = order();
    whmcs('CreateAccount', $service);
    $plain = getenv('DEPLO_CALLBACK_SECRET');
    $save = fn (string $value) => $db->prepare('UPDATE tblservers SET accesshash = ? WHERE id = ?')->execute([$value, SERVER_ID]);
    $save(base64_encode($plain));
    try {
        $body = happens('service.ready', $service, ['only_build' => true])['body'];
        same(401, callback($body, null, null, 'guess')[0], 'another secret');
        same(401, callback($body, null, null, base64_encode($plain))[0], 'the encrypted text is not the secret');
        same(200, callback($body)[0], 'the secret');
        same('Active', row($service)['domainstatus'], 'active');
    } finally {
        $save($plain);
    }
});

test('callback: the order leaves the Module Queue once it is ready', 'fake', function () {
    fake('set', ['ready_after' => 600]);
    $service = order();
    whmcs('CreateAccount', $service);
    happens('service.ready', $service);
    same([['service', $service['id'], 'deplo', 'CreateAccount']], logged('queue'), 'resolved');
});

test('a quantity is refused: it would be paid and not delivered', 'fake', function () {
    $service = order();
    has('quantity', whmcs('CreateAccount', $service, ['qty' => 3]), 'message');
    same([], logged('module'), 'Deplo is not asked');
    same('success', whmcs('CreateAccount', $service, ['qty' => '1']), 'one is fine');
});

test('callback: the same event twice', 'fake', function () {
    fake('set', ['ready_after' => 600, 'sent_by' => 'billing']);
    $service = order();
    whmcs('CreateAccount', $service);
    $body = happens('service.ready', $service)['body'];
    same(200, callback($body)[0], 'second time');
    same(200, callback($body)[0], 'third time');
    same(1, count(logged('email')), 'one activation email');
    same('Scegli la tua password', logged('email')[0]['customsubject'], 'in the language of the customer');
    same(false, str_contains(json_encode(logged('module')), 'one-time-token'), 'the link is not in the log');
});

test('callback: a late "ready" does not reactivate a suspended service', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    whmcs('SuspendAccount', $service);
    same(200, happens('service.ready', $service)['status'], 'callback');
    same('Suspended', row($service)['domainstatus'], 'still suspended');
});

test('callback: a late "ready" does not bring an old address back', 'fake', function () {
    fake('set', ['ready_after' => 600, 'sent_by' => 'billing']);
    $service = order(['options' => ['deplo_dedicated_ips' => 1]]);
    whmcs('CreateAccount', $service);
    $ready = happens('service.ready', $service, ['only_build' => true, 'created_at' => '2026-01-01T00:00:00Z'])['body'];
    same(false, str_contains($ready, '198.51.113.77'), 'it has the old address');
    same(200, happens('service.address_changed', $service)['status'], 'a new address');
    same(200, callback($ready)[0], 'ready, late');
    same(['Active', '198.51.113.77', 1], [row($service)['domainstatus'], row($service)['dedicatedip'], count(logged('email'))], 'active, new address, email sent');
});

test('callback: when the email does not leave, Deplo tries again', 'fake', function () {
    fake('set', ['ready_after' => 600, 'sent_by' => 'billing']);
    $service = order();
    whmcs('CreateAccount', $service);
    touch(getenv('WHMCS_MAIL_BROKEN_FLAG'));
    $first = happens('service.ready', $service);
    unlink(getenv('WHMCS_MAIL_BROKEN_FLAG'));
    same(500, $first['status'], 'not received');
    same('Active', row($service)['domainstatus'], 'the service works anyway');
    has('could not send', logged('activity')[0]['message'], 'the staff know');
    setStatus($service, 'Suspended');
    same(200, callback($first['body'])[0], 'second attempt');
    same(200, callback($first['body'])[0], 'third attempt');
    same(['Suspended', 1, 1], [row($service)['domainstatus'], count(logged('email')), count(logged('activity'))], 'only the email, once');
});

test('callback: an order cancelled while Deplo prepares it is closed there too', 'fake', function () {
    fake('set', ['ready_after' => 13, 'sent_by' => 'billing']);
    $service = order();
    has('preparing', whmcs('CreateAccount', $service), 'not ready yet');
    setStatus($service, 'Cancelled');
    sleep(3);
    same(200, happens('service.ready', $service)['status'], 'received');
    same('Cancelled', row($service)['domainstatus'], 'as WHMCS left it');
    same([], logged('email'), 'nobody gets a link');
    fake('set', ['answers' => [['status' => 503, 'body' => '{"error":{"code":"unavailable","message":"Deplo is busy.","owner":"deplo"}}']]]);
    cron();
    whmcs('ClientArea', $service);
    same('active', deplo_state($service)['state'], 'Deplo did not answer');
    cron();
    same('closing', deplo_state($service)['state'], 'closed at the next run');
    has('closed', logged('activity')[0]['message'], 'the staff know');
    $calls = count(logged('module'));
    cron();
    same($calls, count(logged('module')), 'and then nothing more to do');
});

test('the cron leaves alone a service that is open again', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    setStatus($service, 'Cancelled');
    happens('service.ready', $service);
    setStatus($service, 'Active');
    cron();
    same('active', deplo_state($service)['state'], 'still there');
});

test('callback: a cancelled service stays cancelled', 'fake', function () {
    foreach (['Cancelled', 'Fraud'] as $status) {
        $service = order();
        whmcs('CreateAccount', $service);
        whmcs('TerminateAccount', $service);
        setStatus($service, $status);
        $later = ['created_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 5)];
        happens('service.state_changed', $service, ['state' => 'closing'] + $later);
        same($status, row($service)['domainstatus'], 'closing');
        happens('service.deleted', $service, $later);
        same($status, row($service)['domainstatus'], 'deleted');
    }
});

test('an unpaid order that Deplo never had can be closed', 'fake', function () {
    $service = order();
    has('There is no service', whmcs('SuspendAccount', $service), 'nothing to suspend: a payment must still create it');
    same('success', whmcs('TerminateAccount', $service), 'nothing to close');
    setStatus($service, 'Active');
    has('There is no service', whmcs('TerminateAccount', $service), 'one that should be there is a problem to see');
});

test('the test of the connection prepares the table, or says what is missing', 'any', function () {
    global $db;
    $db->exec('DROP TABLE IF EXISTS mod_deplo_events');
    same(true, whmcs('TestConnection')['success'], 'works');
    same('InnoDB', $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_NAME = 'mod_deplo_events'")->fetchColumn(), 'with transactions');
    $db->exec('DROP TABLE mod_deplo_events');
    $db->exec("CREATE USER IF NOT EXISTS 'weak'@'localhost'");
    $db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON whmcs.* TO 'weak'@'localhost'");
    $root = WHMCS\Database\Capsule::connection()->getPdo();
    WHMCS\Database\Capsule::connection()->setPdo(new PDO('mysql:dbname=whmcs;unix_socket=' . getenv('WHMCS_DB'), 'weak', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    try {
        has('CREATE', whmcs('TestConnection')['error'], 'the missing permission');
    } finally {
        WHMCS\Database\Capsule::connection()->setPdo($root);
    }
    same(true, whmcs('TestConnection')['success'], 'works again');
});

test('a page speaks the language the visitor chose', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    same('Open the panel', deplo_MetaData()['ServiceSingleSignOnLabel'], 'staff and cron');
    $_SESSION['Language'] = 'french';
    try {
        same('fr', array_search(whmcs('ClientArea', $service)['vars']['deplo_text'], Deplo\Whmcs\Texts::ALL, true), 'not the one of the profile');
        same(Deplo\Whmcs\Texts::ALL['fr']['enter_failed'], whmcs('ServiceSingleSignOn', $service, ['serverport' => '9'])['errorMsg'], 'errors too');
        same(Deplo\Whmcs\Texts::ALL['fr']['open'], deplo_MetaData()['ServiceSingleSignOnLabel'], 'and the link of the sidebar');
    } finally {
        unset($_SESSION['Language']);
    }
});

test('a client edited by API with only some fields', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    foreach ($GLOBALS['stub_hooks']['ClientEdit'] as $hook) {
        $hook(['userid' => $service['userid'], 'firstname' => 'Maria', 'olddata' => $service['client']]);
    }
    same(['name' => 'Maria Rossi', 'locale' => 'it'], lastRequest('ClientEdit'), 'the others as they were');
    same([], logged('activity'), 'no trouble');
});

test('callback: deleted, usage warning, new address', 'fake', function () {
    $service = order(['options' => ['deplo_dedicated_ips' => 1]]);
    whmcs('CreateAccount', $service);
    same(200, happens('service.usage_warning', $service)['status'], 'warning');
    has('83%', logged('activity')[0]['message'], 'how full');

    $old = happens('service.address_changed', $service, ['only_build' => true, 'created_at' => '2026-01-01T00:00:00Z'])['body'];
    $old = str_replace('198.51.113.77', '192.0.2.1', $old);
    same(200, happens('service.address_changed', $service)['status'], 'moved');
    same('198.51.113.77', row($service)['dedicatedip'], 'new IP');
    same(200, callback($old)[0], 'an older event, late');
    same('198.51.113.77', row($service)['dedicatedip'], 'does not win');
    $said = array_column(logged('activity'), 'message');
    has('new address. IP: ', end($said), 'staff can give an address without moving the service');

    same(200, happens('service.deleted', $service)['status'], 'deleted');
    same('Terminated', row($service)['domainstatus'], 'closed');
});

test('callback: the test of the connection', 'fake', function () {
    same(200, happens('connection.test', ['id' => 0])['status'], 'received');
    rename(getenv('WHMCS_API_BROKEN_FLAG') . '.off', getenv('WHMCS_API_BROKEN_FLAG'));
    same(500, happens('connection.test', ['id' => 0])['status'], 'WHMCS refuses its own API to a callback');
    rename(getenv('WHMCS_API_BROKEN_FLAG'), getenv('WHMCS_API_BROKEN_FLAG') . '.off');
    same(401, callback('{"id":"evt_a","type":"connection.test","created_at":"2026-12-25T10:00:00Z"}', null, null, 'guess')[0], 'only with the right secret');
});

test('callback: what staff do in Deplo shows in WHMCS', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    $calls = count(logged('module'));
    foreach (['suspended' => 'Suspended', 'active' => 'Active', 'closing' => 'Terminated'] as $state => $status) {
        same(200, happens('service.state_changed', $service, ['state' => $state, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 5)])['status'], $state);
        same($status, row($service)['domainstatus'], $status);
    }
    foreach (array_slice(logged('module'), $calls) as $entry) {
        same('Callback service.state_changed', $entry['action'], 'Deplo is not called back');
    }
});

test('callback: a late event does not undo what came after', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    $at = fn (int $seconds) => ['only_build' => true, 'created_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $seconds)];
    $late = happens('service.state_changed', $service, ['state' => 'suspended'] + $at(-60))['body'];
    whmcs('SuspendAccount', $service);
    whmcs('UnsuspendAccount', $service);
    same(200, callback($late)[0], 'staff suspended before the customer paid');
    same('Active', row($service)['domainstatus'], 'still active');

    $late = happens('service.state_changed', $service, ['state' => 'suspended'] + $at(10))['body'];
    same(200, callback(happens('service.deleted', $service, $at(20))['body'])[0], 'deleted');
    same(200, callback($late)[0], 'suspended, before that');
    same('Terminated', row($service)['domainstatus'], 'still closed');
});

test('callback: unknown service, unknown event, not JSON, GET', 'fake', function () {
    $service = order();
    whmcs('CreateAccount', $service);
    $body = happens('service.ready', $service, ['only_build' => true])['body'];
    same(200, callback(str_replace('"order_id":"' . $service['id'], '"order_id":"77777', $body))[0], 'no such service: no point in trying again');
    same(200, callback(str_replace('service.ready', 'service.something_new', $body))[0], 'an event of the future');
    same(400, callback('not json')[0], 'not JSON');
    same(400, callback('{"id":"x"}')[0], 'incomplete');
    file_get_contents(getenv('CALLBACK_URL'), false, stream_context_create(['http' => ['ignore_errors' => true]]));
    has('405', $http_response_header[0], 'GET');
});
