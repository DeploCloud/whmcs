<?php
// What Deplo tells on its own, over HTTP, in every order and at every moment.

/** Callback entries of the module log are not calls to Deplo. */
function callsToDeplo(): int
{
    return count(array_filter(logged('module'), fn ($entry) => !str_starts_with($entry['action'], 'Callback')));
}

test('callback: wrong, missing, old or foreign signature', 'fake', function () {
    $service = preparing();
    $body = event('service.ready', $service);
    $now = time();
    same(401, callback($body, '')[0], 'missing');
    same(401, callback($body, 'nonsense')[0], 'nonsense');
    same(401, callback($body, "t=$now,v1=" . str_repeat('0', 64))[0], 'wrong');
    same(401, callback($body, signature($body, 'guess'))[0], 'another secret');
    same(401, callback($body, signature($body, at: $now - 310))[0], 'old');
    same(401, callback($body, signature($body, at: $now + 360))[0], 'from the future');
    same(401, callback(str_replace('evt_', 'evt_x', $body), signature($body))[0], 'changed on the way');
    same(200, callback($body, signature($body, 'another-deplo-of-the-same-whmcs-43-letters_'))[0], 'another Deplo of this WHMCS');
    same('Pending', status($service), 'nothing happened');
    same([200, 'Done'], callback($body), 'the right one');
    same('Active', status($service), 'active');
});

foreach (['encrypted' => 'encrypt', 'plain' => 'strval', 'with a line break' => fn ($secret) => "$secret\n"] as $how => $save) {
    test("callback: the secret is saved $how", 'fake', function () use ($save) {
        global $db;
        $plain = getenv('DEPLO_CALLBACK_SECRET');
        $service = preparing();
        $db->prepare('UPDATE tblservers SET accesshash = ? WHERE id = ?')->execute([$save($plain), SERVER_ID]);
        $body = event('service.ready', $service);
        same(401, callback($body, signature($body, 'guess'))[0], 'another secret');
        same(401, callback($body, signature($body, encrypt($plain)))[0], 'an encrypted text is not the secret');
        same(200, callback($body)[0], 'the secret');
        same('Active', status($service), 'active');
    });
}

test('callback: a server without a secret accepts nothing', 'fake', function () {
    $service = preparing();
    server(['accesshash' => '']);
    $body = event('service.ready', $service);
    same(401, callback($body, signature($body, ''))[0], 'an empty secret is no secret');
});

test('callback: the same event three times', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing(['client' => ['language' => 'italian']]);
    $body = happens('service.ready', $service)['body'];
    same([200, 'Already received'], callback($body), 'second time');
    same([200, 'Already received'], callback($body), 'third time');
    same(['Scegli la tua password'], array_column(logged('emails'), 'subject'), 'one activation email, in the language of the customer');
    same(false, str_contains(json_encode(logged('module')), 'one-time-token'), 'the link is not in the log');
});

test('callback: the same event twice at the same moment', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing();
    set('MailDelayMs', '300');
    $body = event('service.ready', $service);
    same([200, 200], array_column(callbacks([$body, $body]), 0), 'both received');
    same(['Active', 1], [status($service), count(logged('emails'))], 'active, one email');
});

test('callback: the first events ever, all at the same moment', 'fake', function () {
    global $db;
    $service = active();
    for ($i = 0; $i < 5; $i++) {
        $db->exec('DROP TABLE IF EXISTS mod_deplo_events');
        $bodies = array_map(fn (int $n) => event('service.address_changed', $service, $n), range(1, 5));
        same([200], array_values(array_unique(array_column(callbacks($bodies), 0))), 'received');
        same(1, count($db->query("SHOW KEYS FROM mod_deplo_events WHERE Key_name = 'PRIMARY'")->fetchAll()), 'the table has its key');
        same([200, 'Already received'], callback($bodies[0]), 'and knows them');
    }
});

test('callback: different events at the same moment', 'fake', function () {
    $service = active(['options' => ['deplo_dedicated_ips' => 1]]);
    $bodies = [event('service.state_changed', $service, 5, ['state' => 'suspended']), event('service.address_changed', $service, 6), event('service.usage_warning', $service, 7)];
    same([200, 200, 200], array_column(callbacks($bodies), 0), 'all received');
    same(['Suspended', '198.51.113.77', 2], [status($service), row($service)['dedicatedip'], count(notes())], 'all done');
});

test('callback: while the cron runs', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $services = [preparing(), preparing(), active()];
    Shop::close((int) row($services[0])['orderid']);
    $bodies = array_map(fn ($service) => event('service.ready', $service), $services);
    same([200, 200, 200], array_column(callbacks($bodies, meanwhile: fn () => days(1)), 0), 'all received');
    Cron::run();
    same(['closing', 'Active', 'Active'], [inDeplo($services[0])['state'], status($services[1]), status($services[2])], 'all right');
});

test('callback: while WHMCS changes the entry of the queue', 'fake', function () {
    global $db;
    fake('set', ['sent_by' => 'billing']);
    $service = preparing();
    $db->beginTransaction();
    $db->exec("UPDATE tblmodulequeue SET num_retries = num_retries + 1 WHERE service_id = $service");
    same(200, callbacks([event('service.ready', $service)], meanwhile: fn () => $db->commit())[0][0], 'received');
    same('Active', status($service), 'status');
    same([], queue($service), 'nothing for the staff');
});

test('callback: it arrives while WHMCS waits for Create', 'fake', function () {
    fake('set', ['ready_after' => 1, 'tell_first' => true, 'sent_by' => 'billing']);
    $service = active();
    same([[], 1], [queue($service), count(logged('emails'))], 'nothing for the staff, one email');
});

test('callback: it arrives while WHMCS waits for Create, and Deplo then answers badly', 'fake', function () {
    fake('set', ['ready_after' => 600, 'slow_reads' => 1, 'tell_first' => true]);
    $order = order();
    Shop::pay($order->invoice);
    same(['Active', []], [status($order->service), queue($order->service)], 'active, nothing for the staff');
});

test('callback: a late "ready" does not reactivate a suspended service', 'fake', function () {
    $service = active();
    press($service, 'Suspend');
    same(200, happens('service.ready', $service)['status'], 'callback');
    same('Suspended', status($service), 'still suspended');
});

test('callback: a late "ready" does not bring an old address back', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing(['options' => ['deplo_dedicated_ips' => 1]]);
    $ready = event('service.ready', $service, -60);
    same(false, str_contains($ready, '198.51.113.77'), 'it has the old address');
    same(200, happens('service.address_changed', $service)['status'], 'a new address');
    same(200, callback($ready)[0], 'ready, late');
    same(['Active', '198.51.113.77', 1], [status($service), row($service)['dedicatedip'], count(logged('emails'))], 'active, new address, email sent');
});

test('callback: when the email does not leave, Deplo tries again', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing();
    set('MailBroken', 'on');
    $first = happens('service.ready', $service);
    set('MailBroken', '');
    same(500, $first['status'], 'not received');
    same('Active', status($service), 'the service works anyway');
    has('could not send', notes()[0], 'the staff know');
    press($service, 'Suspend');
    same(200, callback($first['body'])[0], 'second attempt');
    same(200, callback($first['body'])[0], 'third attempt');
    same(['Suspended', 1, 1], [status($service), count(logged('emails')), count(notes())], 'only the email, once');
});

test('callback: a customer who turned off product emails still gets the service', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing(['client' => ['email_preferences' => '{"general":1,"product":0}']]);
    same(500, happens('service.ready', $service)['status'], 'the email did not leave');
    same('Active', status($service), 'active');
    has('turned off the product emails', implode(notes()), 'the staff know');
    same([], logged('emails'), 'nothing is sent');
});

test('callback: a cancelled service stays cancelled', 'fake', function () {
    foreach (['Cancelled', 'Fraud'] as $status) {
        $service = active();
        press($service, 'Terminate');
        Shop::editService($service, ['domainstatus' => $status]);
        same(200, callback(event('service.state_changed', $service, 5, ['state' => 'closing']))[0], 'closing');
        same($status, status($service), 'as it was');
        same(200, callback(event('service.deleted', $service, 6))[0], 'deleted');
        same($status, status($service), 'as it was');
    }
});

test('callback: deleted, usage warning, new address', 'fake', function () {
    $service = active(['options' => ['deplo_dedicated_ips' => 1]]);
    same(200, happens('service.usage_warning', $service)['status'], 'warning');
    has('83%', notes()[0], 'how full');

    $old = str_replace('198.51.113.77', '192.0.2.1', event('service.address_changed', $service, -60));
    same(200, happens('service.address_changed', $service)['status'], 'moved');
    same('198.51.113.77', row($service)['dedicatedip'], 'new IP');
    same(200, callback($old)[0], 'an older event, late');
    same('198.51.113.77', row($service)['dedicatedip'], 'does not win');
    has('new address. IP: ', notes()[1], 'staff can give an address without moving the service');

    same(200, happens('service.deleted', $service)['status'], 'deleted');
    same('Terminated', status($service), 'closed');
});

test('callback: the test of the connection', 'fake', function () {
    same(200, happens('connection.test', 0)['status'], 'received');
    set('NoAdminForApi', 'on');
    // 401 where the secret is encrypted: without the API nobody can read it.
    same(true, happens('connection.test', 0)['status'] >= 400, 'WHMCS refuses its own API to a callback');
    set('NoAdminForApi', '');
    $body = '{"id":"evt_a","type":"connection.test","created_at":"2026-12-25T10:00:00Z"}';
    same(401, callback($body, signature($body, 'guess'))[0], 'only with the right secret');
});

test('callback: what staff do in Deplo shows in WHMCS', 'fake', function () {
    $service = active();
    $calls = callsToDeplo();
    foreach (['suspended' => 'Suspended', 'active' => 'Active', 'closing' => 'Terminated'] as $state => $status) {
        same(200, callback(event('service.state_changed', $service, 5, ['state' => $state]))[0], $state);
        same($status, status($service), $status);
    }
    same($calls, callsToDeplo(), 'Deplo is not called back');
});

test('a service suspended by the staff of Deplo is not started by a payment', 'fake', function () {
    $service = active();
    days(20);
    callback(event('service.state_changed', $service, 5, ['state' => 'suspended']));
    pay($service);
    same('Suspended', status($service), 'still suspended');
    has('only staff can start it again', queue($service)['UnsuspendAccount'], 'what the staff read');
    callback(event('service.state_changed', $service, 10, ['state' => 'active']));
    same('Active', status($service), 'when they start it');
});

test('callback: a late event does not undo what came after', 'fake', function () {
    $service = active();
    $late = event('service.state_changed', $service, -60, ['state' => 'suspended']);
    fake('set', ['services' => [$service => ['state' => 'active', 'by_staff' => false] + inDeplo($service)]]);
    press($service, 'Suspend');
    press($service, 'Unsuspend');
    same(200, callback($late)[0], 'staff suspended before the customer paid');
    same('Active', status($service), 'still active');

    $late = event('service.state_changed', $service, 10, ['state' => 'suspended']);
    same(200, callback(event('service.deleted', $service, 20))[0], 'deleted');
    same(200, callback($late)[0], 'suspended, before that');
    same('Terminated', status($service), 'still closed');
});

test('callback: every order of arrival ends the same', 'fake', function () {
    foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $order) {
        $service = active();
        $bodies = [event('service.state_changed', $service, 5, ['state' => 'suspended']), event('service.state_changed', $service, 6, ['state' => 'active']), event('service.state_changed', $service, 7, ['state' => 'closing'])];
        foreach ($order as $i) {
            same(200, callback($bodies[$i])[0], 'received');
        }
        same('Terminated', status($service), 'the last thing that happened, in the order ' . implode($order));
    }
});

test('callback: the clock of WHMCS is two minutes ahead', 'fake', function () {
    $service = active();
    press($service, 'Suspend');
    press($service, 'Unsuspend');
    $fromDeplo = fn (string $state, int $seconds) => callback($body = event('service.state_changed', $service, $seconds - 120, ['state' => $state]), signature($body, null, time() - 120))[0];
    same([200, 'Active'], [$fromDeplo('suspended', -60), status($service)], 'from before');
    same([200, 'Suspended'], [$fromDeplo('suspended', 2), status($service)], 'staff of Deplo, after the payment');
});

test('callback: a service waiting to be closed is not opened again', 'fake', function () {
    $service = active();
    fake('set', ['moving' => true]);
    press($service, 'Terminate');
    Shop::editService($service, ['domainstatus' => 'Cancelled']);
    $old = event('service.state_changed', $service, 1, ['state' => 'suspended']);
    same([200, 'Cancelled'], [callback($old)[0], status($service)], 'still cancelled');
    fake('set', ['moving' => false]);
    $late = event('service.state_changed', $service, -5, ['state' => 'suspended']);
    Cron::run();
    same([200, 'Cancelled', 'closing'], [callback($late)[0], status($service), inDeplo($service)['state']], 'closed');
});

test('callback: a link the staff replaced is not sent any more', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing();
    $event = event('service.ready', $service, -5);
    WHMCS\Database\Capsule::table('tblhosting')->where('id', $service)->update(['domainstatus' => 'Active']);
    same('success', press($service, 'Resend activation link'), 'a new link');
    same(200, callback($event)[0], 'then the old one arrives');
    same(1, count(logged('emails')), 'only the new one is sent');
});

test('callback: ready for a service deleted in WHMCS', 'fake', function () {
    $service = preparing();
    Shop::delete((int) row($service)['orderid']);
    same(200, happens('service.ready', $service)['status'], 'received');
    has('close it in Deplo', notes()[0], 'the staff know');
});

test('callback: an old event after each command of the billing', 'fake', function () {
    foreach ([[[], 'Suspend', 'active', 'Suspended'], [['Suspend'], 'Unsuspend', 'suspended', 'Active'], [[], 'Terminate', 'active', 'Terminated'], [['Terminate'], 'Cancel the closure', 'closing', 'Suspended']] as [$before, $button, $old, $status]) {
        $service = active();
        foreach ([...$before, $button] as $press) {
            $press === 'Cancel the closure' && otherwise('M39') ? Shop::editService($service, ['domainstatus' => 'Active']) : null;
            usleep(3000);
            $now = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');
            $body = happens('service.state_changed', $service, ['only_build' => true, 'state' => $old, 'created_at' => $now])['body'];
            usleep(3000);
            fake('set', ['services' => [$service => ['state' => ['Suspend' => 'active', 'Unsuspend' => 'suspended', 'Terminate' => 'active', 'Cancel the closure' => 'closing'][$press], 'by_staff' => false] + inDeplo($service)]]);
            same('success', press($service, $press), $press);
        }
        same([200, $status], [callback($body)[0], status($service)], "an old \"$old\" after $button");
    }
});

test('callback: two events of the same second', 'fake', function () {
    $service = active();
    $at = gmdate('Y-m-d\TH:i:', time() + 60);
    $before = happens('service.state_changed', $service, ['only_build' => true, 'created_at' => $at . '07.100Z', 'state' => 'suspended'])['body'];
    $after = happens('service.state_changed', $service, ['only_build' => true, 'created_at' => $at . '07.900Z', 'state' => 'active'])['body'];
    same([200, 200], [callback($after)[0], callback($before)[0]], 'received');
    same('Active', status($service), 'the last thing that happened');
});

test('callback: a service moved to another Deplo does not listen to the old one', 'fake', function () {
    $service = active();
    Shop::editService($service, ['server' => 9]);
    same([200, 'No such service here'], callback(event('service.deleted', $service)), 'received');
    same('Active', status($service), 'as it was');
});

test('callback: unknown service, unknown event, not JSON, GET', 'fake', function () {
    $service = active();
    $body = event('service.ready', $service);
    same(200, callback(str_replace("\"order_id\":\"$service", '"order_id":"77777', $body))[0], 'no such service: no point in trying again');
    same(200, callback(str_replace("\"order_id\":\"$service\"", '"order_id":"INV-7"', $body))[0], 'a number that is no number');
    same(200, callback(str_replace('service.ready', 'service.something_new', $body))[0], 'an event of the future');
    same(200, callback(str_replace('"state":"active"', '"state":"on_holiday"', event('service.state_changed', $service, 5, ['state' => 'active'])))[0], 'a state of the future');
    same('Active', status($service), 'nothing changed');
    foreach (['not json', '{"id":"x"}', '', '[]', '"text"', 'null', '{"id":"x","type":"service.ready","created_at":"x","service":"y"}'] as $wrong) {
        same(400, callback($wrong)[0], $wrong === '' ? 'empty' : $wrong);
    }
    file_get_contents(getenv('CALLBACK_URL'), false, stream_context_create(['http' => ['ignore_errors' => true]]));
    has('405', $http_response_header[0], 'GET');
});

foreach ([
    'during an update' => [fn () => set('Version', 'older'), fn () => set('Version', getenv('WHMCS_VERSION'))],
    'to a banned address' => [fn () => $db->exec("INSERT INTO tblbannedips (ip, reason) VALUES ('127.0.0.1', 'Too many logins')"), fn () => $db->exec('DELETE FROM tblbannedips')],
    'in maintenance' => [fn () => set('MaintenanceMode', 'on'), fn () => set('MaintenanceMode', '')],
] as $when => [$close, $open]) {
    test("callback: WHMCS answers by itself $when", 'fake', function () use ($close, $open) {
        $service = preparing();
        $body = event('service.ready', $service);
        $close();
        $status = callback($body)[0];
        $open();
        $received = $status >= 200 && $status < 300;
        same($received ? 'Active' : 'Pending', status($service), "an event is received only when it is saved (HTTP $status)");
        $received || same(200, callback($body)[0], 'the next attempt');
        same('Active', status($service), 'active in the end');
    });
}

test('callback: the database of WHMCS has a problem', 'fake', function () {
    global $db;
    $service = preparing();
    $body = event('service.ready', $service);
    $db->exec('RENAME TABLE tblservers TO away');
    try {
        $status = callback($body)[0];
    } finally {
        $db->exec('RENAME TABLE away TO tblservers');
    }
    same(500, $status, 'not received');
    same(200, callback($body)[0], 'the next attempt');
    same('Active', status($service), 'active');
});

test('a name with an emoji in Deplo', 'fake', function () {
    $service = active();
    fake('set', ['services' => [$service => ['team' => '🚀 Società'] + inDeplo($service)]]);
    same('success', press($service, 'Suspend'), 'command');
    has('🚀 Società', Pages::adminService($service), 'staff page');
    $log = array_column(logged('module'), 'response');
    same('}', substr(end($log), -1), 'the log is whole, not cut at the emoji');
    same([200, 'Done'], callback(event('service.state_changed', $service, 5, ['state' => 'closing'])), 'callback');
    same('Terminated', status($service), 'closed');
});
