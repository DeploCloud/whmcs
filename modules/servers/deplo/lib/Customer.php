<?php

namespace Deplo\Whmcs;

use WHMCS\Database\Capsule;

/** A client of WHMCS as Deplo knows it: number, name, email and language, nothing else. */
final class Customer
{
    /** Short: whoever saves a client in WHMCS is waiting. */
    private const TIMEOUT = 3;

    public static function creation(array $params): array
    {
        $client = $params['clientsdetails'];
        $client['language'] = Texts::language($client['language'] ?? null);
        return ['id' => (string) $params['userid']] + self::nameAndLanguage($client) + ['email' => self::text($client['email'])];
    }

    /** Tells every Deplo where the client has a service. */
    public static function edited(array $vars): void
    {
        $userId = (int) $vars['userid'];
        $email = self::text($vars['email'] ?? '');
        $emailChanged = $email !== '' && isset($vars['olddata']['email']) && $email !== self::text($vars['olddata']['email']);
        $used = [];
        foreach (Capsule::table('tblhosting')->where('userid', $userId)->get() as $service) {
            $used[(int) $service->server] = true;
        }
        foreach (Capsule::table('tblservers')->where('type', 'deplo')->get() as $server) {
            if (!isset($used[(int) $server->id])) {
                continue;
            }
            try {
                $deplo = new Client(self::connection($server), self::TIMEOUT);
                $deplo->call('ClientEdit', 'id', 'PATCH', "/customers/$userId", self::nameAndLanguage($vars));
                if ($emailChanged) {
                    // On its own: Deplo refuses it after the activation, and would refuse the name with it.
                    $deplo->call('ClientEdit email', 'id', 'PATCH', "/customers/$userId", ['email' => $email]);
                }
            } catch (DeploError $e) {
                if (!in_array($e->reason, ['customer_activated', 'customer_not_found'], true)) {
                    logActivity('Deplo: the change of this client was not sent. ' . $e->getMessage(), $userId);
                }
            }
        }
    }

    private static function nameAndLanguage(array $client): array
    {
        $locale = Texts::locale($client['language'] ?? null);
        return ['name' => self::text($client['firstname'] . ' ' . $client['lastname'])] + ($locale ? ['locale' => $locale] : []);
    }

    /** The same fields WHMCS gives to the functions of a module. */
    private static function connection(object $server): array
    {
        return [
            'serverhostname' => $server->hostname,
            'serverip' => $server->ipaddress,
            'serverpassword' => Service::whmcs('DecryptPassword', ['password2' => $server->password])['password'] ?? '',
            'serversecure' => !empty($server->secure),
            'serverport' => $server->port,
        ];
    }

    private static function text(string $value): string
    {
        return trim(html_entity_decode($value, ENT_QUOTES));
    }
}
