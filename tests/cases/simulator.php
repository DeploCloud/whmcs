<?php
// The simulator itself, against spec/*.md: what is wrong here makes every other test lie.

test('simulator: what each answer of a module does', 'fake', function () {
    foreach (['success', 'No room'] as $text) {
        same($text, Module::text(fn () => $text), $text);
    }
    foreach (['', null, true, 1, ['x']] as $answer) {
        same('An unknown error occurred', Module::text(fn () => $answer), json_encode($answer));
    }
    same('Broken', Module::text(fn () => throw new Exception('Broken')), 'an exception');
});

test('simulator: $params has every key WHMCS sends, in order', 'fake', function () {
    $service = active(['domain' => 'testdomain.com']);
    $params = Module::params($service, 'create');
    same(54, count($params), 'keys');
    same(['whmcsVersion', 'accountid', 'serviceid', 'addonId', 'userid', 'domain', 'username', 'password', 'packageid', 'pid', 'serverid', 'status', 'qty', 'type', 'producttype', 'moduletype', 'configoption1'], array_slice(array_keys($params), 0, 17), 'the first ones');
    same(['testdoma', 10, 'deplo', '', false, 'http'], [$params['username'], strlen($params['password']), $params['moduletype'], $params['configoption2'], $params['serversecure'], $params['serverhttpprefix']], 'values');
    same('', Module::params(active(), 'create')['username'], 'no domain, no username');
    same(['', 51], [$params['clientsdetails']['language'], count($params['clientsdetails'])], 'client');
});

test('simulator: hooks, queue and logs around a command', 'fake', function () {
    $seen = [];
    foreach (['PreModuleSuspend', 'AfterModuleSuspend', 'AfterModuleSuspendFailed'] as $point) {
        add_hook($point, 1, function (array $vars) use (&$seen, $point) {
            $seen[] = [$point, $vars['params']['serviceid'], $vars['failureResponseMessage'] ?? null];
        });
    }
    $service = active();
    press($service, 'Suspend');
    press($service, 'Terminate');
    press($service, 'Suspend');
    press($service, 'Suspend');
    $error = 'This service is closed. Fix it in WHMCS.';
    same([['PreModuleSuspend', $service, null], ['AfterModuleSuspend', $service, null], ['PreModuleSuspend', $service, null], ['AfterModuleSuspendFailed', $service, $error]], array_slice($seen, 0, 4), 'hooks');
    same([['last_attempt_error' => $error, 'num_retries' => 1]], $GLOBALS['db']->query('SELECT last_attempt_error, num_retries FROM tblmodulequeue WHERE completed = 0')->fetchAll(), 'one entry, tried twice');
    add_hook('PreModuleUnsuspend', 1, fn () => ['abortcmd' => true]);
    has('Aborted', press($service, 'Unsuspend'), 'a hook can stop a command');
});

test('simulator: the cron in the documented order', 'fake', function () {
    $seen = [];
    foreach (['PreCronJob', 'DailyCronJob', 'AfterCronJob'] as $point) {
        add_hook($point, 1, function () use (&$seen, $point) {
            $seen[] = $point;
        });
    }
    add_hook('PreAutomationTask', 1, function (array $vars) use (&$seen) {
        $seen[] = $vars['task'];
    });
    Cron::run();
    same(['PreCronJob', 'AfterCronJob'], $seen, 'every five minutes');
    $seen = [];
    Cron::run(daily: true);
    same(['PreCronJob', 'CreateInvoices', 'CancellationRequests', 'AutoSuspensions', 'AutoTerminations', 'FixedTermTerminations', 'UpdateServerUsage', 'DailyCronJob', 'AfterCronJob'], $seen, 'once a day');
});

test('simulator: the errors of the local API', 'fake', function () {
    $service = active();
    $error = fn (string $command, array $values): string => localAPI($command, $values)['message'] ?? 'none';
    same('Parameter setting is required', $error('GetConfigurationValue', []), 'no setting');
    same('Invalid name for parameter setting', $error('GetConfigurationValue', ['setting' => 'Nope']), 'unknown setting');
    same('Service ID Not Found', $error('UpdateClientProduct', ['serviceid' => 77777, 'status' => 'Active']), 'unknown service');
    same('Client Not Found', $error('GetClientsDetails', ['clientid' => 77777]), 'unknown client');
    $email = ['id' => $service, 'customtype' => 'product', 'customsubject' => 'Hi', 'custommessage' => 'Hello'];
    same('none', $error('SendEmail', $email), 'a good email');
    same('A related ID is required', $error('SendEmail', ['id' => 0] + $email), 'no service');
    same('Invalid message type provided', $error('SendEmail', ['customtype' => 'x'] + $email), 'wrong type');
    same('The custom variables you provided are invalid.', $error('SendEmail', ['customvars' => base64_encode(serialize('x'))] + $email), 'wrong variables');
    same(false, decrypt('never-encrypted-text') === 'never-encrypted-text', 'text that was not encrypted comes back as garbage');
});

test('simulator: an email cannot use what WHMCS forbids', 'fake', function () {
    if (versionIs('8.13')) {
        return; // Smarty 3.1.48 cannot even report its errors on PHP 8.1: WHMCS patches it, the simulator does not.
    }
    $service = active();
    foreach (['{include file="x"}', '{$smarty.server.PHP_SELF}', '{"x"|strtoupper}'] as $text) {
        $answer = localAPI('SendEmail', ['id' => $service, 'customtype' => 'product', 'customsubject' => 'Hi', 'custommessage' => $text]);
        same('Sending Failed. Please see documentation.', $answer['message'] ?? '', $text);
    }
    same([], logged('emails'), 'nothing leaves');
});

test('simulator: the module log hides what the module asks to hide', 'fake', function () {
    logModuleCall('deplo', 'x', 'key=abc123', ['answer' => 'abc123'], '', ['abc123', '']);
    same(['key=******', true], [logged('module')[0]['request'], str_contains(logged('module')[0]['response'], '[answer] => ******')], 'stars of the same length');
});
