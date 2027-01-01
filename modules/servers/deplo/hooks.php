<?php
// WHMCS loads this file on every page: https://developers.whmcs.com/hooks/module-hooks/

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

add_hook('AfterCronJob', 1, function (): void {
    foreach (['DeploError', 'Client', 'Texts', 'Service', 'Callback'] as $class) {
        require_once __DIR__ . "/lib/$class.php";
    }
    try {
        Deplo\Whmcs\Callback::closeCancelled();
    } catch (Throwable $e) {
        logActivity('Deplo: the cancelled orders were not checked. ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
    }
});

foreach (['CancelOrder', 'FraudOrder'] as $hook) {
    add_hook($hook, 1, function (array $vars): void {
        foreach (['DeploError', 'Client', 'Texts', 'Service', 'Callback'] as $class) {
            require_once __DIR__ . "/lib/$class.php";
        }
        try {
            Deplo\Whmcs\Callback::orderClosing((int) $vars['orderid']);
        } catch (Throwable $e) {
            logActivity("Deplo: close the suspended services of order $vars[orderid] by hand. " . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    });
}

add_hook('ClientEdit', 1, function (array $vars): void {
    foreach (['DeploError', 'Client', 'Texts', 'Service', 'Customer'] as $class) {
        require_once __DIR__ . "/lib/$class.php";
    }
    try {
        Deplo\Whmcs\Customer::edited($vars);
    } catch (Throwable $e) {
        // Whatever happens here, the client is saved.
        logActivity('Deplo: the change of this client was not sent. ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine(), (int) $vars['userid']);
    }
});
