<?php

namespace Deplo\Whmcs;

/** What the functions of the module share: how a WHMCS service is told to Deplo, and back. */
final class Service
{
    private const LOCALES = [
        'english' => 'en', 'italian' => 'it', 'spanish' => 'es', 'german' => 'de', 'french' => 'fr', 'portuguese-br' => 'pt-BR',
    ];
    private const STATES = [
        'provisioning' => 'In preparation', 'active' => 'Active', 'suspended' => 'Suspended',
        'closing' => 'Closing', 'deleted' => 'Closed', 'failed' => 'Creation failed',
    ];

    /** Runs a WHMCS command, which answers "success" or a message for the staff. */
    public static function command(string $action, callable $work): string
    {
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
        $client = $params['clientsdetails'];
        $text = fn (string $value): string => trim(html_entity_decode($value, ENT_QUOTES));
        $locale = self::LOCALES[strtolower($client['language'] ?? '')] ?? null;
        $domain = trim($params['domain'] ?? '');
        $addons = self::addons($params);
        return [
            'order_id' => self::id($params),
            'product' => self::product($params),
            'customer' => [
                'id' => (string) $params['userid'],
                'name' => $text($client['firstname'] . ' ' . $client['lastname']),
                'email' => $text($client['email']),
            ] + ($locale ? ['locale' => $locale] : []),
        ] + ($addons ? ['addons' => $addons] : []) + ($domain === '' ? [] : ['domain' => $domain]);
    }

    public static function plan(array $params): array
    {
        return ['product' => self::product($params), 'addons' => (object) self::addons($params)];
    }

    public static function state(array $service): string
    {
        return self::STATES[$service['state']] ?? (string) $service['state'];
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

    /** Keeps the "Dedicated IP" of WHMCS equal to the main dedicated IP in Deplo, together with other changes. */
    public static function save(int $serviceId, array $service, array $change = []): void
    {
        $dedicated = array_filter($service['ips'] ?? [], fn (array $ip): bool => $ip['kind'] === 'dedicated');
        $change += $dedicated ? ['dedicatedip' => reset($dedicated)['address']] : ['unset' => ['dedicatedip']];
        self::whmcs('UpdateClientProduct', ['serviceid' => $serviceId] + $change);
    }

    public static function emailActivationLink(int $serviceId, string $url): void
    {
        self::whmcs('SendEmail', [
            'id' => $serviceId,
            'customtype' => 'product',
            'customsubject' => 'Choose your password',
            'custommessage' => '<p>Hello,</p><p>open this link to choose your password and enter your service:</p>'
                . '<p><a href="{$deplo_activation_url}">{$deplo_activation_url}</a></p>'
                . '<p>The link works only once. If it has expired, ask us for a new one.</p>',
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
        if (!empty($params['addonId'])) {
            throw new DeploError('Sell Deplo as a product, not as a product addon.');
        }
        return (string) $params['serviceid'];
    }

    private static function product(array $params): string
    {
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
            if (!ctype_digit((string) $value)) {
                throw new DeploError("The configurable option $name must be a whole number, not \"$value\".");
            }
            if ((int) $value > 0) {
                $addons[substr($name, strlen('deplo_'))] = (int) $value;
            }
        }
        return $addons;
    }
}
