<?php
// What customers and staff see.

const LANGUAGES = ['english' => 'en', 'italian' => 'it', 'spanish' => 'es', 'german' => 'de', 'french' => 'fr', 'portuguese-br' => 'pt-BR'];

/** Whether WHMCS asks our module for a service in this state (E64). */
function asked(int $service): bool
{
    return status($service) === 'Active' || !otherwise('E64');
}

test('the page of an active service', 'fake', function () {
    $service = active(['client' => ['language' => 'italian']]);
    $box = box($service);
    foreach (['Stato Attivo', "Indirizzo https://n8n-$service.apps.example.com", 'Indirizzo IP 203.0.113.10', 'Apri il tuo pannello'] as $part) {
        has($part, $box, 'the page');
    }
    has("href=\"https://n8n-$service.apps.example.com\"", page($service), 'link');
    has("&amp;id=$service&amp;dosinglesignon=1", page($service), 'login');
});

test('the page of a service in every other state', 'fake', function () {
    $states = [
        'We are preparing your service' => preparing(),
        'Your service is suspended. Your data is safe.' => active(),
        'Closing' => active(),
        'Closed' => active(),
    ];
    [$preparing, $suspended, $closing, $deleted] = array_values($states);
    press($suspended, 'Suspend');
    press($closing, 'Terminate');
    happens('service.deleted', $deleted);
    Shop::editService($deleted, ['domainstatus' => 'Cancelled']);
    foreach ($states as $text => $service) {
        $box = box($service);
        asked($service) ? has($text, $box, 'the box') : same('', $box, 'WHMCS does not ask us');
        $login = str_contains(page($service), 'dosinglesignon');
        same($service === $suspended && asked($service), $login, "a button to enter: $text");
    }
    happens('service.failed', $preparing);
    asked($preparing) && has('We could not prepare your service', box($preparing), 'failed');
});

test('the page in every theme, state and language', 'fake', function () {
    $services = ['preparing' => preparing(), 'active' => active(['domain' => 'flows.example.com', 'options' => ['deplo_dedicated_ips' => 1]]), 'suspended' => active(), 'closed' => active()];
    press($services['suspended'], 'Suspend');
    press($services['closed'], 'Terminate');
    days(1);
    foreach (Pages::themes() as $theme) {
        foreach (LANGUAGES as $language => $code) {
            $_SESSION['Language'] = $language;
            foreach ($services as $name => $service) {
                $html = page($service, $theme);
                $texts = Deplo\Whmcs\Texts::ALL[$code];
                $state = ['preparing' => 'provisioning', 'closed' => 'closing'][$name] ?? $name;
                same(asked($service), str_contains($html, 'module-client-area'), "$theme, $language, $name");
                asked($service) && has(htmlspecialchars($texts[$state], ENT_QUOTES), $html, "$theme, $language, $name");
                has('Shop n8n-small', $html, "$theme draws the rest of the page");
            }
        }
    }
});

test('nothing secret and no stray HTML in the page', 'fault', function () {
    $service = active();
    $answer = bodyOf(logged('module')[0]['response']);
    answers(['status' => 200, 'body' => json_encode(['state' => '<b>new</b>', 'url' => 'javascript:alert(1)', 'ips' => [['address' => '<i>1</i>', 'kind' => 'shared']]] + $answer)]);
    $html = page($service);
    foreach (['<b>new</b>', 'javascript:', '<i>1</i>'] as $bad) {
        same(false, str_contains($html, $bad), $bad);
    }
});

test('the customer reads six languages, and English for the others', 'fake', function () {
    $service = active();
    $seen = [];
    server(['port' => 9]);
    foreach (array_keys(LANGUAGES) as $language) {
        $_SESSION['Language'] = $language;
        $seen[] = $read = box($service);
        same(true, $read !== '', $language);
        $seen[] = Pages::login($service)[1];
        $seen[] = Pages::loginLabel();
    }
    same(18, count(array_unique($seen)), 'all different');
    $_SESSION['Language'] = 'turkish';
    same($seen[0], box($service), 'English');
    $keys = array_map(fn ($texts) => array_keys($texts), Deplo\Whmcs\Texts::ALL);
    same(1, count(array_unique(array_map('json_encode', $keys))), 'the same texts in every language');
});

test('a page speaks the language the visitor chose', 'fake', function () {
    $service = active(['client' => ['language' => 'italian']]);
    same('Open the panel', Pages::loginLabel(), 'staff and cron');
    $_SESSION['Language'] = 'french';
    $texts = Deplo\Whmcs\Texts::ALL['fr'];
    has($texts['open'], box($service), 'not the one of the profile');
    same($texts['open'], Pages::loginLabel(), 'and the link of the sidebar');
    server(['port' => 9]);
    has($texts['enter_failed'], Pages::login($service)[1], 'errors too');
});

test('the theme of a shop can bring its own template', 'fake', function () {
    $service = active();
    mkdir($dir = '/themes/six/modules/servers/deplo', 0777, true);
    file_put_contents("$dir/clientarea.tpl", 'Ours: {$deplo_state|escape} {$deplo_url|escape}');
    try {
        has('Ours: Active https://n8n-', page($service, 'six'), 'with our values');
    } finally {
        unlink("$dir/clientarea.tpl");
        rmdir($dir);
    }
});

test('what the customer reads in the usage tab', 'fake', function () {
    $service = active();
    days(1);
    $html = page($service);
    has('812MB / 10240MB', $html, 'disk');
    has(otherwise('E53') ? '5120MB / 0MB' : '5120MB / UnlimitedMB', preg_replace('~\s+~', ' ', $html), 'traffic');
});

test('entering the panel', 'fake', function () {
    $service = active();
    same(['https://panel.example.com/login/link/one-time-token', ''], Pages::login($service), 'link');
    same(false, str_contains(json_encode(logged('module')), 'one-time-token'), 'not in the log');
    press($service, 'Suspend');
    [$address, $refusal] = Pages::login($service);
    otherwise('E65') ? has('must be active', $refusal, 'WHMCS refuses') : same('', $refusal, 'suspended');
    press($service, 'Terminate');
    [$address, $refusal] = Pages::login($service);
    same(null, $address, 'closed');
    otherwise('E65') || has('This service is closed.', $refusal, 'why');
    Shop::editService($service, ['server' => 0]);
    same('Server ID not found.', Pages::login($service)[1], 'without a server WHMCS does not ask us');
});

test('staff page', 'fake', function () {
    $service = active(['client' => ['firstname' => '<b>Mario']]);
    $html = Pages::adminService($service);
    foreach (['State', 'Address', 'IP addresses', 'Team', 'App', 'Customer in Deplo'] as $label) {
        has(">$label</td>", $html, 'field');
    }
    has('&lt;b&gt;Mario Rossi apps', $html, 'escaped');
    has('href="https://panel.example.com/extensions/hosting/customers?customer=', $html, 'link');
    press($service, 'Terminate');
    has('Deleted on', Pages::adminService($service), 'when it goes');
});

test('the pages of a service without a server', 'fake', function () {
    $service = active();
    Shop::editService($service, ['server' => 0]);
    has('Fill in the hostname', Pages::adminService($service), 'staff');
    has('We cannot show the state', box($service), 'customer');
    has('Fill in the hostname', press($service, 'Suspend'), 'command');
});
