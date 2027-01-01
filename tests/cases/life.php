<?php
// From the order to the end of a service, the way WHMCS runs it: orders, payments, the cron, buttons.

test('a whole life: pay, enter, suspend, reactivate, change plan, close', 'any', function () {
    global $products, $real;
    $real || fake('set', ['ready_after' => 1]);
    $service = active();
    same('success', press($service, 'Create'), 'creating again does no damage');

    [$address, $refusal] = Pages::login($service);
    has('https://', $address, "login link $refusal");

    foreach (['Suspend', 'Suspend', 'Unsuspend', 'Unsuspend'] as $button) {
        same('success', press($service, $button), $button);
    }
    Shop::editService($service, ['packageid' => Shop::product($products['large'])]);
    same('success', press($service, 'Change Package'), 'plan changed');
    $real || same('n8n-large', inDeplo($service)['product'], 'the plan in Deplo');

    days(1);
    same(false, str_starts_with(row($service)['lastupdate'], '0000'), 'usage saved');

    same('success', press($service, 'Terminate'), 'closed');
    same('success', press($service, 'Terminate'), 'closing again does no damage');
    Shop::editService($service, ['packageid' => Shop::product($products['small'])]);
    has('closed', press($service, 'Create'), 'a closed order is not created again');

    if (otherwise('M39')) {
        has('must be active', press($service, 'Cancel the closure'), 'WHMCS does not let staff press it');
        return;
    }
    foreach ([1, 2] as $time) {
        same('success', press($service, 'Cancel the closure'), "closure cancelled, time $time");
        same('Suspended', status($service), 'suspended again');
    }
    same('success', press($service, 'Unsuspend'), 'and it starts');
    has('not closing', press($service, 'Cancel the closure'), 'nothing to cancel');
    same('Active', status($service), 'WHMCS did not change');
    same('success', press($service, 'Terminate'), 'closed for good');
});

test('live: the callback of Deplo activates the order', 'live', function () {
    global $products;
    $order = order();
    Shop::pay($order->invoice);
    $service = $order->service;
    try {
        for ($i = 0; $i < 600 && !array_filter(logged('module'), fn ($entry) => $entry['action'] === 'Callback service.ready'); $i++) {
            sleep(1);
        }
        same('Active', status($service), 'active by itself');
        Shop::pay(Shop::upgradeProduct($service, Shop::product($products['large'])));
        Shop::pay(Shop::upgradeOptions($service, ['deplo_dedicated_ips' => 1]));
        same([], queue($service), 'a larger plan, then a dedicated IP');
        for ($i = 0; $i < 180 && !row($service)['dedicatedip']; $i++) {
            sleep(1);
        }
        same(true, (bool) filter_var(row($service)['dedicatedip'], FILTER_VALIDATE_IP), 'its address arrives by itself');
    } finally {
        same('success', press($service, 'Terminate'), 'closed');
    }
});

test('each way to set up a product', 'fake', function () {
    $order = order(['setup' => 'order']);
    same('Active', status($order->service), 'at checkout');

    $order = order(['setup' => 'payment']);
    same([null, 'Pending'], [inDeplo($order->service), status($order->service)], 'not before the payment');
    Shop::pay($order->invoice);
    same('Active', status($order->service), 'at the payment');

    $order = order(['setup' => 'on']);
    Shop::pay($order->invoice);
    same('Pending', status($order->service), 'paid, and waiting for the staff');
    same('success', Shop::accept($order->id), 'accepted');
    same('Active', status($order->service), 'when staff accept');

    $order = order(['setup' => '']);
    Shop::pay($order->invoice);
    same('success', Shop::accept($order->id, create: false), 'accepted without creating');
    same([null, 'Pending'], [inDeplo($order->service), status($order->service)], 'still not created');
    same('success', press($order->service, 'Create'), 'by hand');
    same('Active', status($order->service), 'when staff press Create');
});

test('accepting an order that already works', 'fake', function () {
    $order = order();
    Shop::pay($order->invoice);
    same('success', Shop::accept($order->id), 'accepted');
    same(['Active', []], [status($order->service), queue($order->service)], 'as it was');
});

test('accepting an order Deplo needs time for', 'fake', function () {
    fake('set', ['ready_after' => 600, 'slow_reads' => 1]);
    $order = order(['setup' => 'on']);
    has('preparing', Shop::accept($order->id), 'what the staff read');
    same(200, happens('service.ready', $order->service)['status'], 'callback');
    same('Active', status($order->service), 'active');
    // Under another name in the queue the entry stays, and only costs the staff a click.
    same([], queue($order->service), 'nothing left in the queue');
    same('success', Shop::accept($order->id), 'accepting again');
});

test('still preparing: the callback activates the service later', 'fake', function () {
    fake('set', ['ready_after' => 600, 'slow_reads' => 1]);
    $order = order(['options' => ['deplo_dedicated_ips' => 1], 'client' => ['language' => 'english']]);
    Shop::pay($order->invoice);
    $service = $order->service;
    same('Pending', status($service), 'not active yet');
    has('preparing', queue($service)['CreateAccount'], 'what the staff read');
    $read = Pages::login($service)[1];
    has(otherwise('E65') ? 'must be active' : 'being prepared', $read, 'the customer knows');
    same(200, happens('service.ready', $service)['status'], 'callback');
    same('Active', status($service), 'active');
    same('203.0.113.77', row($service)['dedicatedip'], 'its IP');
    same([], logged('emails'), 'Deplo sends the activation link, not WHMCS');
    same('success', press($service, 'Create'), 'creating again');
});

test('a service ready while WHMCS waits for it', 'fake', function () {
    fake('set', ['ready_after' => 1]);
    $from = microtime(true);
    active();
    same(true, microtime(true) - $from < 5, 'without waiting longer');
});

test('Create waits ten seconds, then lets the staff go on', 'fault', function () {
    fake('set', ['ready_after' => 600]);
    $order = order();
    $from = microtime(true);
    Shop::pay($order->invoice);
    same(true, microtime(true) - $from < 14, 'no longer');
    has('preparing', queue($order->service)['CreateAccount'], 'what the staff read');
});

test('a creation that fails', 'fake', function () {
    $service = preparing();
    same(200, happens('service.failed', $service)['status'], 'callback');
    same('Pending', status($service), 'not active');
    has('The app did not start.', notes()[0], 'staff can read why');
    has('The app did not start.', queue($service)['CreateAccount'], 'in the queue too');
    has('The app did not start.', Pages::adminService($service), 'and in the service page');
    same('success', press($service, 'Create'), 'Create tries again');
    same([], queue($service), 'and the queue is empty');
});

test('a creation that failed is sold again with another product', 'fake', function () {
    $service = preparing();
    happens('service.failed', $service);
    Shop::editService($service, ['packageid' => Shop::product('wordpress')]);
    same('success', press($service, 'Create'), 'started again');
    same('wordpress', inDeplo($service)['product'], 'as the new product');
});

test('a creation that fails at once says why and how to go on', 'fault', function () {
    $service = active();
    $failed = array_merge(bodyOf(logged('module')[0]['response']), ['state' => 'failed', 'error' => ['code' => 'deploy_failed', 'message' => 'The app did not start.', 'owner' => 'provider']]);
    answers(['status' => 202, 'body' => json_encode($failed)]);
    same('Deplo could not create this service: The app did not start. Run Create again to retry.', press($service, 'Create'), 'message');
});

test('managed is ready at once', 'fake', function () {
    $service = active(['product' => 'managed-s']);
    same('203.0.113.77', row($service)['dedicatedip'], 'its IP');
});

test('the whole first month, then the second', 'fake', function () {
    $service = active();
    days(20);
    same('Active', status($service), 'nothing to pay yet');
    pay($service);
    same(['Active', []], [status($service), queue($service)], 'renewed, and the module has nothing to do');
    days(12);
    same('Active', status($service), 'second month');
});

test('an overdue service is suspended, and starts again when it is paid', 'fake', function () {
    $service = active();
    days(20);
    days(14);
    same(['Suspended', 'Overdue on Payment'], [status($service), row($service)['suspendreason']], 'after the days of grace');
    same('suspended', inDeplo($service)['state'], 'in Deplo');
    same(['pay_url' => 'https://billing.example.com/clientarea.php?action=invoices'], lastRequest('SuspendAccount'), 'with the link to pay');
    days(1);
    same([], queue($service), 'the next day too');
    pay($service);
    same(['Active', 'active'], [status($service), inDeplo($service)['state']], 'started');
});

test('the link to pay only over HTTPS', 'fake', function () {
    set('SystemURL', 'http://billing.example.com');
    $service = active();
    same('success', press($service, 'Suspend'), 'suspended');
    same([], lastRequest('SuspendAccount'), 'no link');
});

test('a service nobody pays is closed, and can come back', 'fake', function () {
    $service = active();
    days(20);
    days(14);
    days(30);
    same(['Terminated', 'closing'], [status($service), inDeplo($service)['state']], 'closed');
    if (!otherwise('M39')) {
        same('success', press($service, 'Cancel the closure'), 'the customer calls');
        same(['Suspended', 'suspended'], [status($service), inDeplo($service)['state']], 'back');
    }
});

test('an unpaid order that Deplo never had', 'fake', function () {
    $order = order();
    days(4);
    same('Pending', status($order->service), 'nothing to suspend: a payment must still create it');
    has('There is no service', queue($order->service)['SuspendAccount'], 'what the staff read');
    days(30);
    same('Terminated', status($order->service), 'closed in WHMCS');
    $order = order();
    Shop::editService($order->service, ['domainstatus' => 'Active']);
    has('There is no service', press($order->service, 'Terminate'), 'one that should be there is a problem to see');
});

test('an unpaid order that Deplo is still preparing', 'fake', function () {
    fake('set', ['ready_after' => 600, 'lost_answers' => 1]);
    $service = order(['setup' => 'order'])->service;
    days(4);
    has('still preparing', queue($service)['SuspendAccount'], 'not yet');
    same(200, happens('service.ready', $service)['status'], 'ready');
    same('Active', status($service), 'active');
    days(1);
    same(['Suspended', 'suspended'], [status($service), inDeplo($service)['state']], 'the cron comes back every day');
});

test('a cancellation asked by the customer, now or at the end of the period', 'fake', function () {
    [$now, $later] = [active(), active()];
    Shop::requestCancellation($now, 'Immediate');
    Shop::requestCancellation($later, 'End of Billing Period');
    days(1);
    same(['Cancelled', 'closing', 'Active'], [status($now), inDeplo($now)['state'], status($later)], 'the first day');
    days(31);
    same(['Cancelled', 'closing'], [status($later), inDeplo($later)['state']], 'the end of the period');
});

test('a cancellation that Deplo cannot do now', 'fake', function () {
    $service = active();
    Shop::requestCancellation($service, 'Immediate');
    fake('set', ['moving' => true]);
    days(0);
    same('active', inDeplo($service)['state'], 'staff of Deplo are moving it');
    fake('set', ['moving' => false]);
    Cron::run();
    days(1);
    same(['Cancelled', 'closing'], [status($service), inDeplo($service)['state']], 'closed once it can');
});

test('an order cancelled, or marked as fraud, closes what works', 'fake', function () {
    foreach (['Cancelled', 'Fraud'] as $why) {
        $order = order(['setup' => 'order']);
        Shop::close($order->id, $why);
        same('closing', inDeplo($order->service)['state'], $why);
    }
});

test('an order cancelled while Deplo prepares it is closed there too', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing();
    Shop::close((int) row($service)['orderid']);
    $status = status($service);
    same(200, happens('service.ready', $service)['status'], 'received');
    same($status, status($service), 'as WHMCS left it');
    same([], logged('emails'), 'nobody gets a link');
    answers(refusal(503, 'unavailable', 'deplo', 'Deplo is busy.'));
    Cron::run();
    same('active', inDeplo($service)['state'], 'Deplo did not answer');
    Cron::run();
    same('closing', inDeplo($service)['state'], 'closed at the next run');
    has('closed', notes()[0], 'the staff know');
    $calls = count(logged('module'));
    Cron::run();
    same($calls, count(logged('module')), 'and then nothing more to do');
});

test('a suspended service of a cancelled order is closed in Deplo too', 'fake', function () {
    foreach (['Cancelled', 'Fraud'] as $why) {
        $service = active();
        same('success', Module::command($service, 'SuspendAccount'), 'suspended');
        Shop::close((int) row($service)['orderid'], $why);
        Cron::run();
        same('closing', inDeplo($service)['state'], $why);
    }
});

test('an active service set back to pending, in an order then cancelled', 'fake', function () {
    foreach (['Cancelled', 'Fraud'] as $why) {
        $service = active();
        $order = (int) row($service)['orderid'];
        Shop::setBackToPending($order);
        Shop::close($order, $why);
        Cron::run();
        same('closing', inDeplo($service)['state'], $why);
    }
});

test('an active service of an order cancelled while Deplo is off', 'fault', function () {
    foreach (['Cancelled', 'Fraud'] as $why) {
        $service = active();
        answers(refusal(503, 'unavailable', 'deplo', 'Deplo is off.'));
        Shop::close((int) row($service)['orderid'], $why);
        same('active', inDeplo($service)['state'], 'not closed yet');
        Cron::run();
        same('closing', inDeplo($service)['state'], $why);
        same(true, in_array(status($service), ['Terminated', 'Cancelled', 'Fraud'], true), 'and in WHMCS');
    }
});

test('an unpaid order cancelled is asked to Deplo once', 'fake', function () {
    $order = order();
    Shop::close($order->id);
    Cron::run();
    $calls = count(logged('module'));
    Cron::run();
    same([$calls, []], [count(logged('module')), notes()], 'nothing to do, nothing to say');
});

test('a service that cannot be closed does not stop the others', 'fake', function () {
    [$lost, $moved, $good] = [active(), active(), active()];
    fake('set', ['moving' => true]);
    foreach ([$lost, $moved, $good] as $service) {
        press($service, 'Terminate');
        Shop::editService($service, ['domainstatus' => 'Cancelled']);
    }
    Shop::editService($lost, ['server' => 0]);
    Shop::editService($moved, ['server' => 10]);
    fake('set', ['moving' => false]);
    $calls = count(logged('module'));
    Cron::run();
    same(['active', 'active', 'closing'], array_map(fn (int $id) => inDeplo($id)['state'], [$lost, $moved, $good]), 'the good one is closed');
    same($calls + 1, count(logged('module')), 'the server of another module is not called');
    same(2, count(array_filter(notes(), fn (string $note) => str_contains($note, 'by hand'))), 'the staff know of the others');
    Cron::run();
    same(3, count(array_filter(notes(), fn (string $note) => str_contains($note, 'Deplo: service'))), 'once');
});

test('two services paid together, and Deplo ends the second later', 'fake', function () {
    $service = active();
    days(20);
    days(14);
    answers(refusal(503, 'unavailable', 'deplo', 'Deplo is still working on this service.', ['Retry-After' => '90']));
    pay($service);
    has('still working', queue($service)['UnsuspendAccount'], 'not now');
    same(200, happens('service.state_changed', $service, ['state' => 'active'])['status'], 'then Deplo tells');
    same('Active', status($service), 'active');
    same([], queue($service), 'and nothing left to do');
});

test('the cancelled order holds a suspended service of another module', 'fake', function () {
    $service = active();
    $other = active(['client' => (int) row($service)['userid']]);
    Shop::editService($other, ['orderid' => row($service)['orderid'], 'server' => 10, 'domainstatus' => 'Suspended']);
    Shop::close((int) row($service)['orderid']);
    Cron::run();
    same(['closing', 'active'], [inDeplo($service)['state'], inDeplo($other)['state']], 'only ours is closed');
    same([], notes(), 'nothing to say of the other');
});

test('a shop where WHMCS never loaded hooks.php still closes what was cancelled', 'fake', function () {
    $service = preparing();
    Shop::close((int) row($service)['orderid']);
    happens('service.ready', $service);
    $GLOBALS['hooks'] = [];
    days(1);
    same('closing', inDeplo($service)['state'], 'with the daily usage');
});

test('an order set back to pending and accepted again', 'fake', function () {
    $order = order(['setup' => 'order']);
    Shop::setBackToPending($order->id);
    same('success', Shop::accept($order->id), 'accepted');
    same(['Active', 'active'], [status($order->service), inDeplo($order->service)['state']], 'the same service');
});

test('the cron leaves alone a service that is open again', 'fake', function () {
    $service = preparing();
    $order = (int) row($service)['orderid'];
    Shop::close($order);
    happens('service.ready', $service);
    Shop::setBackToPending($order);
    Shop::accept($order);
    Cron::run();
    same(['Active', 'active'], [status($service), inDeplo($service)['state']], 'still there');
});

test('a deleted order is nothing for the callbacks', 'fake', function () {
    $service = preparing();
    $body = event('service.ready', $service);
    Shop::delete((int) row($service)['orderid']);
    same([200, 'No such service here'], callback($body), 'received');
    Cron::run();
    same(1, count(notes()), 'the staff know, once');
});

test('a fixed term ends', 'fake', function () {
    global $db;
    $service = active();
    $db->exec('UPDATE tblproducts SET autoterminatedays = 10');
    days(10);
    same(['Terminated', 'closing'], [status($service), inDeplo($service)['state']], 'closed');
});

test('a daily run where one Deplo is off still does the rest', 'fake', function () {
    [$off, $on] = [active(), active()];
    Shop::editService($off, ['server' => 9]);
    days(20);
    days(14);
    same(['Active', 'Suspended'], [status($off), status($on)], 'the second one is suspended');
    has('Deplo does not answer', queue($off)['SuspendAccount'], 'the first one waits for the staff');
});

test('staff start an overdue service by hand, and the next day it stops again', 'fake', function () {
    $service = active();
    days(20);
    days(14);
    same('success', press($service, 'Unsuspend'), 'started');
    same(['Active', 'active'], [status($service), inDeplo($service)['state']], 'for today');
    days(1);
    same(['Suspended', 'suspended'], [status($service), inDeplo($service)['state']], 'still overdue');
});

test('a service suspended for another reason is not started by a payment', 'fake', function () {
    $service = active();
    days(20);
    Module::command($service, 'SuspendAccount', ['suspendreason' => 'Spam']);
    pay($service);
    same(['Suspended', 'suspended'], [status($service), inDeplo($service)['state']], 'as staff left it');
});

test('pressing a button twice by mistake, at every step', 'fake', function () {
    $service = active();
    foreach (['Create' => 'Active', 'Suspend' => 'Suspended', 'Unsuspend' => 'Active', 'Terminate' => 'Terminated'] as $button => $status) {
        same(['success', 'success', $status, []], [press($service, $button), press($service, $button), status($service), queue($service)], $button);
    }
    has('closed', press($service, 'Suspend'), 'too late to suspend');
    has('closed', press($service, 'Unsuspend'), 'or to start');
    same('Terminated', status($service), 'still closed');
});

test('a closed service is gone for good once Deplo deletes it', 'fake', function () {
    $service = active();
    press($service, 'Terminate');
    happens('service.deleted', $service);
    otherwise('M39') || has('closed', press($service, 'Cancel the closure'), 'nothing to bring back');
    same('Terminated', status($service), 'closed');
});
