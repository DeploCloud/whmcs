<?php
// What an order tells Deplo: product, extras, quantity, customer; then its upgrades.

test('create sends only number, name, email and language of the customer', 'fake', function () {
    $service = active([
        'client' => ['email' => 'mario@example.com', 'language' => 'italian', 'phonenumber' => '555'], 'domain' => 'flows.example.com',
        'options' => ['deplo_memory_mb' => '1024', 'deplo_dedicated_ips' => 0, 'Support level' => 'Gold'],
    ]);
    same([
        'order_id' => (string) $service, 'product' => 'n8n-small',
        'customer' => ['id' => (string) row($service)['userid'], 'name' => 'Mario Rossi', 'locale' => 'it', 'email' => 'mario@example.com'],
        'addons' => ['memory_mb' => 1024], 'domain' => 'flows.example.com',
    ], lastRequest('CreateAccount'), 'request');
});

test('names with quotes, ampersands and accents arrive as they were typed', 'fake', function () {
    $service = active(['client' => ['firstname' => 'Niccolò "Nic"', 'lastname' => "D'Angelo & Figli <srl>", 'email' => "o'brien@example.com"]]);
    same(['Niccolò "Nic" D\'Angelo & Figli <srl>', "o'brien@example.com"], [lastRequest('CreateAccount')['customer']['name'], lastRequest('CreateAccount')['customer']['email']], 'customer');
    $html = Pages::adminService($service);
    same(false, str_contains($html, '<srl>'), 'and are only text in the page of the staff');
});

test('a client without a name is called like the company, and a name too long is cut', 'fake', function () {
    $service = active(['client' => ['firstname' => '', 'lastname' => '', 'companyname' => 'Rossi & Figli']]);
    same('Rossi & Figli', lastRequest('CreateAccount')['customer']['name'], 'company');
    Shop::editClient((int) row($service)['userid'], ['lastname' => str_repeat('è', 250)]);
    same(str_repeat('è', 200), lastRequest('ClientEdit')['name'], 'cut');
});

test('create leaves out an unknown language', 'fake', function () {
    active(['client' => ['language' => 'turkish']]);
    same(false, isset(lastRequest('CreateAccount')['customer']['locale']), 'no language');
});

test('a name or an email Deplo cannot use', 'fault', function () {
    foreach ([['firstname' => '', 'lastname' => ''], ['email' => 'not an address']] as $client) {
        $order = order(['client' => $client]);
        Shop::pay($order->invoice);
        has('Fix it in WHMCS', queue($order->service)['CreateAccount'] ?? '', json_encode($client));
        same('Pending', status($order->service), 'not active');
    }
});

test('every kind of configurable option', 'fake', function () {
    active(['options' => ['deplo_memory_mb' => '1024', 'deplo_dedicated_ips' => 1]]);
    same(['memory_mb' => 1024, 'dedicated_ips' => 1], lastRequest('CreateAccount')['addons'], 'dropdown and quantity');
    active(['options' => ['deplo_memory_mb' => '0', 'deplo_dedicated_ips' => 0]]);
    same(false, isset(lastRequest('CreateAccount')['addons']), 'zero is nothing');
    active(['options' => ['deplo_dedicated_ips' => false]]);
    same(false, isset(lastRequest('CreateAccount')['addons']), 'a Yes/No left off');

    $order = order(['options' => ['deplo_dedicated_ips' => true]]);
    Shop::pay($order->invoice);
    if (otherwise('M19')) {
        has('must be a whole number, not "Yes"', queue($order->service)['CreateAccount'], 'a Yes/No that comes as a word');
    } else {
        same(['dedicated_ips' => 1], lastRequest('CreateAccount')['addons'], 'a Yes/No left on');
    }
});

test('an extra that is not a whole number is refused before calling Deplo', 'fake', function () {
    foreach (['lots', '1.5', '-1', '1 GB'] as $value) {
        $order = order(['options' => ['deplo_memory_mb' => $value]]);
        Shop::pay($order->invoice);
        has('deplo_memory_mb', queue($order->service)['CreateAccount'] ?? '', $value);
    }
    same([], logged('module'), 'no call');
});

test('a product addon is refused, so it cannot touch its parent service', 'fake', function () {
    $service = active();
    $addon = Shop::addon($service);
    foreach (['SuspendAccount', 'TerminateAccount', 'CreateAccount', 'ChangePackage'] as $function) {
        has('addon', Module::command($service, $function, addon: $addon), $function);
    }
    same('active', inDeplo($service)['state'], 'the parent still works');
});

test('a quantity is refused: it would be paid and not delivered', 'fake', function () {
    $order = order(['qty' => 3]);
    Shop::pay($order->invoice);
    has('quantity', queue($order->service)['CreateAccount'], 'scaling service');
    same([], logged('module'), 'Deplo is not asked');
});

test('three pieces are three services', 'fake', function () {
    $order = order(['pieces' => 3]);
    Shop::pay($order->invoice);
    same(['Active', 'Active', 'Active'], array_map('status', $order->services), 'all active');
    same(3, count(array_filter(array_map('inDeplo', $order->services))), 'in Deplo');
});

test('the hostname of a product of type Server/VPS is not a domain', 'fake', function () {
    $order = order(['type' => 'server', 'domain' => 'my server!']);
    Shop::pay($order->invoice);
    has('cannot be used. Fix it in WHMCS', queue($order->service)['CreateAccount'], 'what the staff read');
});

test('a Managed product refuses a domain', 'fake', function () {
    $order = order(['product' => 'managed-s', 'domain' => 'flows.example.com']);
    Shop::pay($order->invoice);
    has('cannot be used', queue($order->service)['CreateAccount'], 'what the staff read');
    Shop::editService($order->service, ['domain' => '']);
    same('success', press($order->service, 'Create'), 'without it');
});

test('an upgrade of the product, once it is paid', 'fake', function () {
    $service = active();
    $invoice = Shop::upgradeProduct($service, Shop::product('n8n-large'));
    same('n8n-small', inDeplo($service)['product'], 'not before');
    Shop::pay($invoice);
    same([['product' => 'n8n-large', 'addons' => []], 'n8n-large', []], [lastRequest('ChangePackage'), inDeplo($service)['product'], queue($service)], 'after');
});

test('an upgrade of two options is two calls, and ends right', 'fake', function () {
    $service = active(['options' => ['deplo_memory_mb' => '1024', 'deplo_dedicated_ips' => 0]]);
    $before = count(logged('module'));
    Shop::pay(Shop::upgradeOptions($service, ['deplo_memory_mb' => '2048', 'deplo_dedicated_ips' => 1]));
    same(2, count(logged('module')) - $before, 'calls');
    same(['memory_mb' => 2048, 'dedicated_ips' => 1], inDeplo($service)['addons'], 'extras');
    same('203.0.113.77', row($service)['dedicatedip'], 'the new IP');
});

test('an upgrade Deplo refuses waits for the staff', 'fake', function () {
    $service = active();
    Shop::pay(Shop::upgradeProduct($service, Shop::product('n8n-tiny')));
    has('uses 8 GB', queue($service)['ChangePackage'], 'too small');
    same(['n8n-small', 'Active'], [inDeplo($service)['product'], status($service)], 'as before');
    Shop::editService($service, ['packageid' => Shop::product('n8n-large')]);
    same('success', press($service, 'Change Package'), 'staff choose another one');
    same([], queue($service), 'nothing left');
});

test('a service nobody can change: suspended is fine, closed is not', 'fake', function () {
    $service = active();
    press($service, 'Suspend');
    Shop::editService($service, ['packageid' => Shop::product('n8n-large')]);
    same('success', press($service, 'Change Package'), 'suspended');
    press($service, 'Terminate');
    has('closed', press($service, 'Change Package'), 'closed');
});

test('adding a dedicated IP updates it in WHMCS, removing it clears it', 'fake', function () {
    $service = active();
    same('', row($service)['dedicatedip'], 'shared at first');
    Shop::pay(Shop::upgradeOptions($service, ['deplo_dedicated_ips' => 1]));
    same('203.0.113.77', row($service)['dedicatedip'], 'dedicated');
    Shop::pay(Shop::upgradeOptions($service, ['deplo_dedicated_ips' => 0]));
    same('', row($service)['dedicatedip'], 'shared again');
});

test('daily usage, page after page, only on this server', 'fake', function () {
    $mine = [active(), active(['product' => 'n8n-large'])];
    $elsewhere = active();
    Shop::editService($elsewhere, ['server' => 9]);
    days(1);
    same([812, 10240, 5120, 0], array_values(array_intersect_key(row($mine[0]), ['diskusage' => 1, 'disklimit' => 1, 'bwusage' => 1, 'bwlimit' => 1])), 'first');
    same(40960, row($mine[1])['disklimit'], 'second');
    same('0000-00-00 00:00:00', row($elsewhere)['lastupdate'], 'other servers untouched');
    same(1, count(notes()), 'the staff know that the other Deplo is off');
    has('server 9', notes()[0], 'which one');
    server(['disabled' => 1], 9);
    days(1);
    same(1, count(notes()), 'a disabled server is not asked');
});

test('daily usage that repeats the same page ends', 'fault', function () {
    active();
    $page = ['status' => 200, 'body' => '{"usage":[],"next_cursor":"1"}'];
    answers($page, $page, $page, $page);
    days(1);
    same(2, count(array_filter(logged('module'), fn (array $call) => $call['action'] === 'UsageUpdate' && str_contains($call['response'], 'next_cursor":"1"'))), 'two pages, the second like the first');
});
