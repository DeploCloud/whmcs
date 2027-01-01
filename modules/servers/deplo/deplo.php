<?php
// The functions WHMCS calls: https://developers.whmcs.com/provisioning-modules/supported-functions/

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

foreach (['DeploError', 'Client', 'Texts', 'Service', 'Customer', 'Callback'] as $class) {
    require_once __DIR__ . "/lib/$class.php";
}

use Deplo\Whmcs\Callback;
use Deplo\Whmcs\Client;
use Deplo\Whmcs\DeploError;
use Deplo\Whmcs\Service;
use Deplo\Whmcs\Texts;
use WHMCS\Database\Capsule;

function deplo_MetaData(): array
{
    return [
        'DisplayName' => 'Deplo Hosting',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
        'DefaultNonSSLPort' => '80',
        // Customers read it in the sidebar, next to our own button.
        'ServiceSingleSignOnLabel' => empty($_SESSION['Language']) ? 'Open the panel' : Texts::page(null)['open'],
    ];
}

function deplo_ConfigOptions(): array
{
    return [
        'product' => [
            'FriendlyName' => 'Deplo product',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'What Deplo creates for each order',
            'Loader' => 'deplo_ProductLoader',
            'SimpleMode' => true,
        ],
    ];
}

/** Fills the menu of ConfigOptions; WHMCS shows the message of the exception. */
function deplo_ProductLoader(array $params): array
{
    $products = (new Client($params))->call('ProductLoader', 'products', 'GET', '/products')['products'];
    return array_column($products, 'name', 'id')
        ?: throw new DeploError('Deplo has no active product. Create one in Settings > Origin > Products.');
}

function deplo_TestConnection(array $params): array
{
    $result = Service::command('TestConnection', function () use ($params) {
        (new Client($params))->call('TestConnection', 'integration', 'GET', '/ping');
        if (trim($params['serveraccesshash'] ?? '') === '') {
            throw new DeploError('The key works. Now paste the callback secret of Deplo in "Access Hash", or orders in preparation never become active.');
        }
        try {
            Callback::createTable();
        } catch (\Throwable) {
            throw new DeploError('The key works, but WHMCS cannot create the table mod_deplo_events. Give its database user the CREATE permission, then test again.');
        }
    });
    return ['success' => $result === 'success', 'error' => $result === 'success' ? '' : $result];
}

function deplo_CreateAccount(array $params): string
{
    return Service::command('CreateAccount', function () use ($params) {
        $client = new Client($params);
        $service = $client->call('CreateAccount', 'state', 'POST', '/services', Service::creation($params));
        $until = time() + 10;
        try {
            while ($service['state'] === 'provisioning' && time() < $until) {
                sleep(2);
                $service = $client->call('CreateAccount', 'state', 'GET', Service::path($params));
            }
        } catch (DeploError) {
            // The order went through: the callback tells the end.
        }
        // Or it already told it, while this was waiting.
        $waiting = ($params['status'] ?? '') === 'Pending' && $service['state'] === 'provisioning';
        if ($waiting && Capsule::table('tblhosting')->where('id', (int) $params['serviceid'])->value('domainstatus') === 'Active') {
            return;
        }
        if ($service['state'] !== 'active') {
            throw new DeploError(match ($service['state']) {
                'provisioning' => 'Deplo is preparing this service. It becomes active by itself in a few minutes: there is nothing to do.',
                'failed' => 'Deplo could not create this service: ' . ($service['error']['message'] ?? 'no reason given') . ' Run Create again to retry.',
                'suspended' => 'This service already exists in Deplo and is suspended.',
                default => 'This service is already closed in Deplo. Make a new order.',
            });
        }
        Service::save((int) $params['serviceid'], $service);
    });
}

function deplo_SuspendAccount(array $params): string
{
    return Service::command('SuspendAccount', function () use ($params) {
        $site = rtrim((string) (localAPI('GetConfigurationValue', ['setting' => 'SystemURL'])['value'] ?? ''), '/');
        $link = str_starts_with($site, 'https://') ? ['pay_url' => "$site/clientarea.php?action=invoices"] : [];
        (new Client($params))->call('SuspendAccount', 'state', 'POST', Service::path($params, 'suspend'), $link);
        Callback::billingAsked((int) $params['serviceid']);
    });
}

function deplo_UnsuspendAccount(array $params): string
{
    return Service::command('UnsuspendAccount', function () use ($params) {
        (new Client($params))->call('UnsuspendAccount', 'state', 'POST', Service::path($params, 'unsuspend'));
        Callback::billingAsked((int) $params['serviceid']);
    });
}

function deplo_TerminateAccount(array $params): string
{
    return Service::command('TerminateAccount', function () use ($params) {
        $id = (int) $params['serviceid'];
        try {
            (new Client($params))->call('TerminateAccount', 'state', 'POST', Service::path($params, 'terminate'));
        } catch (DeploError $e) {
            // WHMCS also closes the orders nobody paid, and Deplo never had those.
            if ($e->reason !== 'service_not_found') {
                // WHMCS may give up and write Cancelled anyway: then the cron closes it.
                Callback::closeLater($id);
                throw $e;
            }
            if (Capsule::table('tblhosting')->where('id', $id)->value('domainstatus') !== 'Pending') {
                throw $e;
            }
        }
        Callback::billingAsked($id);
    });
}

function deplo_ChangePackage(array $params): string
{
    return Service::command('ChangePackage', function () use ($params) {
        $service = (new Client($params))->call('ChangePackage', 'state', 'POST', Service::path($params, 'change-plan'), Service::plan($params));
        Service::save((int) $params['serviceid'], $service);
    });
}

function deplo_AdminCustomButtonArray(): array
{
    return ['Resend activation link' => 'ResendActivationLink', 'Cancel the closure' => 'CancelTermination'];
}

function deplo_CancelTermination(array $params): string
{
    return Service::command('CancelTermination', function () use ($params) {
        (new Client($params))->call('CancelTermination', 'state', 'POST', Service::path($params, 'cancel-termination'));
        Callback::billingAsked((int) $params['serviceid']);
        if (Capsule::table('tblhosting')->where('id', (int) $params['serviceid'])->value('domainstatus') !== 'Suspended') {
            Service::whmcs('UpdateClientProduct', ['serviceid' => (int) $params['serviceid'], 'status' => 'Suspended']);
        }
    });
}

function deplo_ResendActivationLink(array $params): string
{
    return Service::command('ResendActivationLink', function () use ($params) {
        $link = (new Client($params))->call('ResendActivationLink', 'sent_by', 'POST', "/customers/{$params['userid']}/activation-link");
        if ($link['sent_by'] !== 'billing') {
            return;
        }
        Callback::linkSent((int) $params['serviceid']);
        try {
            Service::emailActivationLink((int) $params['serviceid'], (int) $params['userid'], $link['url']);
        } catch (DeploError $e) {
            throw new DeploError('The link is ready but WHMCS could not send the email. ' . $e->getMessage());
        }
    });
}

/** Staff and customers both land here, so the message is for the customer; the module log has the reason. */
function deplo_ServiceSingleSignOn(array $params): array
{
    $problem = '';
    $result = Service::command('ServiceSingleSignOn', function () use ($params, &$url, &$problem) {
        try {
            $client = new Client($params);
            // Deplo opens the account of whoever bought the service, and WHMCS may have moved it since.
            if (!Service::sameCustomer($client->call('ServiceSingleSignOn', 'state', 'GET', Service::path($params)), $params)) {
                throw new DeploError('In Deplo this service is of another customer.');
            }
            $url = Service::url($client->call('ServiceSingleSignOn', 'url', 'POST', Service::path($params, 'login-link'))['url']);
        } catch (DeploError $e) {
            $problem = $e->reason;
            throw $e;
        }
    });
    if ($result === 'success' && $url !== '') {
        return ['success' => true, 'redirectTo' => $url];
    }
    $texts = Texts::page($params['clientsdetails']['language'] ?? null);
    return ['success' => false, 'errorMsg' => match ($problem) {
        'service_not_ready' => $texts['enter_not_ready'],
        'service_closed' => $texts['enter_closed'],
        default => $texts['enter_failed'],
    }];
}

function deplo_ClientArea(array $params): array
{
    $texts = Texts::page($params['clientsdetails']['language'] ?? null);
    $vars = [
        'deplo_state' => '', 'deplo_url' => '', 'deplo_ips' => '', 'deplo_can_enter' => false, 'deplo_message' => '',
        'deplo_service_id' => (int) $params['serviceid'], 'deplo_text' => $texts,
    ];
    $result = Service::command('ClientArea', function () use ($params, $texts, &$vars) {
        $service = (new Client($params, 5))->call('ClientArea', 'state', 'GET', Service::path($params));
        $same = Service::sameCustomer($service, $params);
        $vars = [
            'deplo_state' => Service::state($service, $texts),
            'deplo_url' => Service::url($service['url'] ?? ''),
            'deplo_ips' => Service::ips($service),
            'deplo_can_enter' => $same && in_array($service['state'], ['active', 'suspended'], true),
            'deplo_message' => $same ? $texts['about_' . $service['state']] ?? '' : $texts['enter_failed'],
        ] + $vars;
    });
    if ($result !== 'success') {
        $vars['deplo_message'] = $texts['state_unknown'];
    }
    return ['templatefile' => 'clientarea', 'vars' => $vars];
}

function deplo_AdminServicesTabFields(array $params): array
{
    $fields = [];
    $text = fn (?string $value): string => $value === null || $value === '' ? '-' : htmlspecialchars($value, ENT_QUOTES);
    $link = fn (string $url, string $label): string => $url === '' ? '-' : '<a href="' . $text($url) . '" target="_blank" rel="noopener">' . $text($label) . '</a>';
    $result = Service::command('AdminServicesTabFields', function () use ($params, &$fields, $text, $link) {
        $service = (new Client($params, 5))->call('AdminServicesTabFields', 'state', 'GET', Service::path($params));
        $url = Service::url($service['url'] ?? '');
        $fields = [
            'State' => $text(Service::state($service, Texts::for('english'))),
            'Address' => $link($url, $url),
            'IP addresses' => $text(Service::ips($service)),
            'Team' => $text($service['team'] ?? null),
            'App' => $text($service['app'] ?? null),
            'Customer in Deplo' => $link(Service::url($service['staff_url'] ?? ''), 'Open'),
        ];
        if (!empty($service['delete_after']) && $service['state'] === 'closing') {
            $fields['Deleted on'] = $text(gmdate('Y-m-d H:i', strtotime($service['delete_after'])) . ' UTC');
        }
        if (!Service::sameCustomer($service, $params)) {
            $fields['Problem'] = $text("In Deplo this service is of another customer, number $service[customer_id]: this client cannot enter.");
        }
        if (!empty($service['error']['message'])) {
            $fields['Problem'] = $text($service['error']['message']);
        }
    });
    return $result === 'success' ? $fields : ['Deplo' => $text($result)];
}

/** Runs once a day for each server. */
function deplo_UsageUpdate(array $params): void
{
    $result = Service::command('UsageUpdate', function () use ($params) {
        // Also here: the hook runs only if WHMCS found hooks.php.
        Callback::closeCancelled();
        $client = new Client($params);
        $cursor = null;
        do {
            $previous = $cursor;
            $page = $client->call('UsageUpdate', 'usage', 'GET', '/usage' . ($cursor === null ? '' : '?cursor=' . rawurlencode($cursor)));
            foreach ($page['usage'] as $usage) {
                $month = $usage['current_month'];
                Capsule::table('tblhosting')->where('server', $params['serverid'])->where('id', $usage['order_id'])->update(array_filter([
                    'diskusage' => $month['disk_mb'],
                    'disklimit' => ($usage['sold']['disk_gb'] ?? 0) * 1024,
                    'bwusage' => $month['traffic_mb'],
                    // 0 is "no limit": Deplo sells speed, not an amount of traffic.
                    'bwlimit' => 0,
                    'lastupdate' => Capsule::raw('now()'),
                ], fn ($value) => $value !== null));
            }
            $cursor = $page['next_cursor'] ?? null;
        } while ($cursor !== null && $cursor !== $previous);
    });
    if ($result !== 'success') {
        logActivity("Deplo: the daily usage of server {$params['serverid']} was not updated. $result");
    }
}
