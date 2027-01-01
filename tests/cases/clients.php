<?php
// A client edited in WHMCS, and the activation link.

function customerInDeplo(int $service): array
{
    return fake('get')['customers'][row($service)['userid']];
}

/** Somebody saves the client of a service in the admin area or in the client area. */
function edit(int $service, array $change, bool $byApi = false): void
{
    Shop::editClient(row($service)['userid'], $change, $byApi);
}

test('a client edited in WHMCS: name and language reach Deplo', 'fake', function () {
    $service = active(['client' => ['language' => 'italian']]);
    edit($service, ['firstname' => "Maria D'Angelo", 'language' => 'french']);
    same(['name' => "Maria D'Angelo Rossi", 'locale' => 'fr'], lastRequest('ClientEdit'), 'request, without the email');
    edit($service, ['language' => '']);
    same(['name' => "Maria D'Angelo Rossi"], lastRequest('ClientEdit'), 'no language chosen');
    same([], notes(), 'nothing to tell the staff');
});

test('a client edited in WHMCS: the email only when it changes', 'fake', function () {
    $service = active();
    edit($service, ['email' => 'new@example.com']);
    same('new@example.com', customerInDeplo($service)['email'], 'before the activation');
    fake('set', ['customers' => [row($service)['userid'] => ['activated' => true] + customerInDeplo($service)]]);
    edit($service, ['email' => 'late@example.com', 'firstname' => 'Maria']);
    same(['Maria Rossi', 'new@example.com'], [customerInDeplo($service)['name'], customerInDeplo($service)['email']], 'after it: the name goes on, the email stays');
    same([], notes(), 'not a problem for the staff');
    has('customer_activated', json_encode(logged('module')), 'only in the module log');
});

test('a client edited in WHMCS: an email Deplo refuses is told to the staff', 'fault', function () {
    $service = active();
    answers(['status' => 200, 'body' => '{"id":"1"}'], refusal(409, 'email_in_use', 'provider', 'This email belongs to another user.'));
    edit($service, ['email' => 'taken@example.com']);
    has('belongs to another user', notes()[0], 'why');
});

test('a client edited in WHMCS: one Deplo is off, the other is updated', 'fake', function () {
    $service = active();
    $client = row($service)['userid'];
    $off = order(['client' => $client])->service;
    Shop::editService($off, ['server' => 9]);
    order(['client' => $client]);
    $before = count(logged('module'));
    $from = microtime(true);
    edit($service, ['firstname' => 'Maria']);
    same(true, microtime(true) - $from < 6, 'the save does not wait');
    same(2, count(logged('module')) - $before, 'one call for each Deplo');
    same(1, count(notes()), 'the staff know');
    has('Deplo does not answer', notes()[0], 'why');
    same('Maria Rossi', customerInDeplo($service)['name'], 'the other one');
});

test('a client edited in WHMCS: nobody waits, no Deplo no call', 'fault', function () {
    $other = order()->service;
    Shop::editService($other, ['server' => 10]);
    edit($other, ['firstname' => 'Maria']);
    edit(order()->service, ['firstname' => 'Maria']);
    same([], notes(), 'a customer Deplo does not know yet is fine');
    same(1, count(logged('module')), 'only the Deplo service made a call');
    $service = active();
    answers(refusal(429, 'rate_limited', 'billing', 'Too many requests.', ['Retry-After' => '9']));
    $from = microtime(true);
    edit($service, ['firstname' => 'Maria']);
    answers(['status' => 200, 'body' => '{}', 'delay_ms' => 7000]);
    edit($service, ['firstname' => 'Maria']);
    same(true, microtime(true) - $from < 6, 'busy or slow');
});

test('a client edited by API with only some fields', 'fake', function () {
    $service = active(['client' => ['language' => 'italian']]);
    edit($service, ['firstname' => 'Maria'], byApi: true);
    same(['name' => 'Maria Rossi', 'locale' => 'it'], lastRequest('ClientEdit'), 'the others as they were');
    same([], notes(), 'no trouble');
});

test('a client without a language has the one of the site', 'fake', function () {
    set('Language', 'italian');
    $service = active();
    same('it', lastRequest('CreateAccount')['customer']['locale'], 'in Deplo');
    otherwise('E64') || has('Apri il tuo pannello', box($service), 'in WHMCS');
});

test('a service moved to another client', 'fake', function () {
    $service = active();
    Shop::editService($service, ['userid' => Shop::client(['firstname' => 'Anna'])]);
    has('There is no customer', press($service, 'Resend activation link'), 'Deplo does not know the new one');
    same('success', press($service, 'Suspend'), 'the service still listens');
});

test('a service moved to another client does not open the account of the first', 'fake', function () {
    $service = active();
    Shop::editService($service, ['userid' => Shop::client(['firstname' => 'Bruno'])]);
    same(null, Pages::login($service)[0], 'no login');
    same([], array_filter(logged('module'), fn (array $call) => $call['action'] === 'ServiceSingleSignOn' && str_contains($call['request'], 'login-link')), 'not even asked');
    otherwise('E65') && Pages::login($service);
    otherwise('E64') || same(false, str_contains(page($service), 'dosinglesignon=1'), 'no button');
    has('another customer', Pages::adminService($service), 'the staff see why');
});

test('a service moved to another client while Deplo prepares it: the link is not for the new one', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = preparing();
    Shop::editService($service, ['userid' => Shop::client(['firstname' => 'Bruno'])]);
    same(200, happens('service.ready', $service)['status'], 'received');
    same(['Active', []], [status($service), logged('emails')], 'active, no email');
    has('another customer', notes()[0], 'the staff know');
});

test('resend the activation link, sent by Deplo', 'fake', function () {
    $service = active();
    same('success', press($service, 'Resend activation link'), 'result');
    same([], logged('emails'), 'no email from WHMCS');
});

test('resend the activation link, sent by WHMCS', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = active(['client' => ['email' => 'mario@example.com', 'language' => 'italian']]);
    $result = press($service, 'Resend activation link');
    same('success', $result, 'result');
    $email = logged('emails')[0];
    same(['mario@example.com', 'Scegli la tua password'], [$email['to'], $email['subject']], 'to the customer, in their language');
    has('<a href="https://panel.example.com/activate/one-time-token">', $email['message'], 'what the customer receives');
    same(false, str_contains(json_encode(logged('module')), 'one-time-token'), 'the link is not in the log');
    set('MailBroken', 'on');
    has('could not send', press($service, 'Resend activation link'), 'says so when the email does not leave');
});

test('the activation email in every language', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    foreach (['english', 'italian', 'spanish', 'german', 'french', 'portuguese-br', 'turkish'] as $language) {
        same('success', press(active(['client' => ['language' => $language]]), 'Resend activation link'), $language);
    }
    same(6, count(array_unique(array_column(logged('emails'), 'subject'))), 'six languages, and English for the others');
    same(7, count(preg_grep('~href="https://panel~', array_column(logged('emails'), 'message'))), 'all with the link');
});

test('a hook of the shop stops the email', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = active();
    add_hook('EmailPreSend', 1, fn () => ['abortsend' => true]);
    has('could not send', press($service, 'Resend activation link'), 'the staff know');
});

test('a customer who turned off product emails', 'fake', function () {
    fake('set', ['sent_by' => 'billing']);
    $service = active(['client' => ['email_preferences' => '{"general":1,"product":0}']]);
    $result = press($service, 'Resend activation link');
    otherwise('L91') || has('could not send', $result, 'the staff know');
    same([], logged('emails'), 'WHMCS sends nothing');
});

test('a customer who already has a password needs no link', 'fake', function () {
    $service = active();
    fake('set', ['customers' => [row($service)['userid'] => ['activated' => true] + customerInDeplo($service)]]);
    has('already activated', press($service, 'Resend activation link'), 'message');
});
