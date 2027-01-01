<?php

namespace Deplo\Whmcs;

use WHMCS\Database\Capsule;

/** What the functions of the module share: how a WHMCS service is told to Deplo, and back. */
final class Service
{
    /** Runs a WHMCS command, which answers "success" or a message for the staff. */
    public static function command(string $action, callable $work): string
    {
        // A status we change from a callback could make WHMCS run the command too, and Deplo did it already.
        if (Callback::$answering) {
            return 'success';
        }
        try {
            $work();
            return 'success';
        } catch (DeploError $e) {
            return $e->getMessage();
        } catch (\Throwable $e) {
            // Without the trace: it shows the arguments, and the key is one of them.
            logModuleCall('deplo', $action, '', get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
            return 'The Deplo module stopped because of an unexpected problem. The module log has the details.';
        }
    }

    /** The path of a service in the API, which knows it by the WHMCS service number. */
    public static function path(array $params, string $action = ''): string
    {
        return '/services/' . self::id($params) . ($action === '' ? '' : "/$action");
    }

    public static function creation(array $params): array
    {
        $domain = trim($params['domain'] ?? '');
        $addons = self::addons($params);
        return [
            'order_id' => self::id($params),
            'product' => self::product($params),
            'customer' => Customer::creation($params),
        ] + ($addons ? ['addons' => $addons] : []) + ($domain === '' ? [] : ['domain' => $domain]);
    }

    public static function plan(array $params): array
    {
        return ['product' => self::product($params), 'addons' => (object) self::addons($params)];
    }

    public static function sameCustomer(array $service, array $params): bool
    {
        return (string) ($service['customer_id'] ?? '') === (string) $params['userid'];
    }

    public static function state(array $service, array $texts): string
    {
        return $texts[$service['state']] ?? (string) $service['state'];
    }

    public static function ips(array $service): string
    {
        return implode(', ', array_column($service['ips'] ?? [], 'address'));
    }

    /** Only web addresses: the value ends up in a link. */
    public static function url(mixed $url): string
    {
        return is_string($url) && preg_match('~^https?://[^\s"\'<>]+$~i', $url) ? $url : '';
    }

    /** Keeps the "Dedicated IP" of WHMCS equal to the main dedicated IP in Deplo. */
    public static function save(int $serviceId, array $service): void
    {
        $dedicated = array_filter($service['ips'] ?? [], fn (array $ip): bool => $ip['kind'] === 'dedicated');
        $address = $dedicated ? reset($dedicated)['address'] : '';
        if ($address !== (string) Capsule::table('tblhosting')->where('id', $serviceId)->value('dedicatedip')) {
            self::whmcs('UpdateClientProduct', ['serviceid' => $serviceId] + ($address === '' ? ['unset' => ['dedicatedip']] : ['dedicatedip' => $address]));
        }
    }

    /** A row of tblservers, with the names WHMCS gives to the functions of a module. */
    public static function connection(object $server): array
    {
        return [
            'serverhostname' => $server->hostname,
            'serverip' => $server->ipaddress,
            'serverpassword' => self::whmcs('DecryptPassword', ['password2' => $server->password])['password'] ?? '',
            'serversecure' => !empty($server->secure),
            'serverport' => $server->port,
        ];
    }

    public static function emailActivationLink(int $serviceId, int $clientId, string $url): void
    {
        $client = self::whmcs('GetClientsDetails', ['clientid' => $clientId])['client'] ?? [];
        // WHMCS answers "success" and sends nothing.
        if (isset($client['email_preferences']['product']) && !$client['email_preferences']['product']) {
            throw new DeploError('This client turned off the product emails: turn them on in the profile of the client, then press Resend activation link.');
        }
        $texts = Texts::for($client['language'] ?? null);
        self::whmcs('SendEmail', [
            'id' => $serviceId,
            'customtype' => 'product',
            'customsubject' => $texts['email_subject'],
            'custommessage' => "<p>{$texts['email_open']}</p>"
                . '<p><a href="{$deplo_activation_url}">{$deplo_activation_url}</a></p>'
                . "<p>{$texts['email_once']}</p>",
            'customvars' => base64_encode(serialize(['deplo_activation_url' => $url])),
        ]);
    }

    public static function whmcs(string $command, array $values): array
    {
        $result = localAPI($command, $values);
        if (($result['result'] ?? '') !== 'success') {
            throw new DeploError("WHMCS could not run $command: " . ($result['message'] ?? 'no reason given'));
        }
        return $result;
    }

    private static function id(array $params): string
    {
        // An addon comes with the number of its parent service: closing it would close the parent.
        if (!empty($params['addonId']) || ($params['model'] ?? null) instanceof \WHMCS\Service\Addon) {
            throw new DeploError('Sell Deplo as a product, not as a product addon.');
        }
        return (string) $params['serviceid'];
    }

    private static function product(array $params): string
    {
        if ((int) ($params['qty'] ?? 1) > 1) {
            throw new DeploError('This order has a quantity above 1, and Deplo would make only one service. In the WHMCS product choose "Multiple Services", not "Scaling Service".');
        }
        return trim($params['configoption1'] ?? '')
            ?: throw new DeploError('Choose the Deplo product in the Module Settings of this WHMCS product.');
    }

    /** Configurable options called deplo_<extra>, for example deplo_memory_mb. */
    private static function addons(array $params): array
    {
        $addons = [];
        foreach ($params['configoptions'] ?? [] as $name => $value) {
            if (!str_starts_with((string) $name, 'deplo_')) {
                continue;
            }
            // A Yes/No option left off can come empty.
            if (!ctype_digit((string) ($value ?: 0))) {
                throw new DeploError("The configurable option $name must be a whole number, not \"$value\".");
            }
            if ((int) $value > 0) {
                $addons[substr($name, strlen('deplo_'))] = (int) $value;
            }
        }
        return $addons;
    }
}
