<?php
// The server, the product and its settings.

test('describes itself and its settings', 'any', function () {
    same('1.1', deplo_MetaData()['APIVersion'], 'API version');
    same(true, deplo_MetaData()['RequiresServer'], 'needs a server');
    $options = deplo_ConfigOptions();
    same(1, count($options), 'one setting');
    same('deplo_ProductLoader', reset($options)['Loader'], 'read from Deplo');
    same(['Resend activation link' => 'ResendActivationLink', 'Cancel the closure' => 'CancelTermination'], deplo_AdminCustomButtonArray(), 'staff buttons');
});

test('test connection works', 'any', function () {
    same(['success' => true, 'error' => ''], testConnection(), 'result');
    same(true, testConnection(['accesshash' => ' ' . getenv('DEPLO_CALLBACK_SECRET') . "\n", 'password' => getenv('DEPLO_KEY') . "\n"])['success'], 'pasted with spaces');
});

test('test connection explains a wrong key', 'fake', function () {
    $result = testConnection(['password' => 'wrong']);
    same(false, $result['success'], 'refused');
    has('This key is not valid', $result['error'], 'message');
});

test('test connection asks for the callback secret', 'any', function () {
    $result = testConnection(['accesshash' => '']);
    same(false, $result['success'], 'not ready');
    has('Access Hash', $result['error'], 'message');
});

test('test connection with an empty form', 'any', function () {
    has('Fill in the hostname', testConnection(['hostname' => ''])['error'], 'no address');
    has('Fill in the hostname', testConnection(['password' => ''])['error'], 'no key');
});

test('the address can be only an IP', 'fake', function () {
    same(true, testConnection(['hostname' => '', 'ipaddress' => '127.0.0.1'])['success'], 'reached');
});

test('the address can be pasted from the browser', 'fake', function () {
    global $url;
    same(true, testConnection(['hostname' => "http://{$url['host']}:{$url['port']}/extensions/hosting", 'port' => null])['success'], 'reached');
});

test('the key never travels without SSL', 'any', function () {
    $result = testConnection(['hostname' => 'panel.example.com', 'secure' => '']);
    same(false, $result['success'], 'refused');
    has('Secure', $result['error'], 'message');
});

test('a port typed in the hostname wins', 'any', function () {
    global $url;
    $port = $url['port'] ?? ($url['scheme'] === 'https' ? 443 : 80);
    same(true, testConnection(['hostname' => "{$url['host']}:$port", 'port' => 9])['success'], 'reached');
});

test('the port WHMCS fills in by default', 'any', function () {
    same('443', Module::serverParams((object) ['id' => 1, 'ipaddress' => '', 'hostname' => 'panel.example.com', 'username' => '', 'password' => '', 'accesshash' => '', 'secure' => 'on', 'port' => null])['serverport'], 'with SSL');
});

test('product menu', 'any', function () {
    global $products, $real;
    $menu = Pages::moduleSettings(Shop::product(''));
    same(true, isset($menu[$products['small']]), 'the product is there');
    $real || same('n8n Small', $menu['n8n-small'], 'with its name');
});

test('product menu says when Deplo refuses', 'fake', function () {
    server(['password' => 'wrong']);
    has('This key is not valid', Pages::moduleSettings(Shop::product('')), 'message');
});

test('product menu without products, or without a server', 'fault', function () {
    global $db;
    answers(['status' => 200, 'body' => '{"products":[]}']);
    has('no active product', Pages::moduleSettings(Shop::product('')), 'nothing to sell');
    $db->exec("DELETE FROM tblservers WHERE type = 'deplo'");
    has('No server found', Pages::moduleSettings(Shop::product('')), 'nobody to ask');
});

test('a product saved without a choice cannot be sold', 'fake', function () {
    $order = order(['product' => '']);
    Shop::pay($order->invoice);
    has('Choose the Deplo product', queue($order->service)['CreateAccount'], 'what the staff read');
    same([], logged('module'), 'Deplo is not asked');
});

test('the test of the connection prepares the table, or says what is missing', 'any', function () {
    global $db;
    $table = fn () => $db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_NAME = 'mod_deplo_events'")->fetchColumn();
    WHMCS\Database\Capsule::statement('SET SESSION default_storage_engine = MyISAM');
    try {
        same(true, testConnection()['success'], 'works');
        same('InnoDB', $table(), 'with transactions, also where MyISAM is the default');
    } finally {
        WHMCS\Database\Capsule::statement('SET SESSION default_storage_engine = InnoDB');
    }
    $db->exec('DROP TABLE mod_deplo_events');
    $db->exec("CREATE USER IF NOT EXISTS 'weak'@'localhost'");
    $db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON whmcs.* TO 'weak'@'localhost'");
    $root = WHMCS\Database\Capsule::connection()->getPdo();
    WHMCS\Database\Capsule::connection()->setPdo(new PDO('mysql:dbname=whmcs;unix_socket=' . getenv('WHMCS_DB'), 'weak', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    try {
        has('CREATE', testConnection()['error'], 'the missing permission');
    } finally {
        WHMCS\Database\Capsule::connection()->setPdo($root);
    }
    same(true, testConnection()['success'], 'works again');
});

test('nothing is logged while the module log is off', 'fake', function () {
    set('ModuleLog', '');
    $service = active();
    page($service);
    press($service, 'Terminate');
    same([], logged('module'), 'module log');
});

test('WHMCS loads the hooks of the module once its settings are saved', 'any', function () {
    same('', setting('ModuleHooks'), 'an empty shop has none');
    Shop::product('');
    same('deplo', setting('ModuleHooks'), 'noted');
    foreach (['AfterCronJob', 'ClientEdit'] as $point) {
        same(true, isset($GLOBALS['hooks'][$point]), $point);
    }
});
