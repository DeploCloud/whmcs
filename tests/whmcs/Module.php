<?php

use WHMCS\Database\Capsule;
use WHMCS\Module\Queue;

/** How WHMCS calls a provisioning module and what it does with the answer: spec/module.md. */
final class Module
{
    /** Function => name in hooks and logs, $params['action'] (M10), status after "success" (M26) */
    private const COMMANDS = [
        'CreateAccount' => ['Create', 'create', 'Active'],
        'SuspendAccount' => ['Suspend', 'suspend', 'Suspended'],
        'UnsuspendAccount' => ['Unsuspend', 'unsuspend', 'Active'],
        'TerminateAccount' => ['Terminate', 'terminate', 'Terminated'],
        'ChangePackage' => ['ChangePackage', 'upgrade', null],
        'Renew' => ['Renew', 'renew', null],
    ];

    public static function load(string $module): void
    {
        require_once "/whmcs/modules/servers/$module/$module.php"; // one process can run many commands
    }

    /** Runs a command on a service, or on a product addon of it, and returns "success" or what staff read. */
    public static function command(int $id, string $function, array $with = [], ?int $addon = null, ?string $status = null): string
    {
        [$name, $action, $after] = self::COMMANDS[$function] ?? ['Custom', $function, null];
        $service = Capsule::table('tblhosting')->where('id', $id)->first();
        if ($function === 'CreateAccount' && !$addon) {
            self::credentials($service);
        }
        $params = self::params($id, $action, $addon);
        $module = $params['moduletype'];
        if ($module === '') {
            return "Required Product Module '' Missing"; // M8
        }
        self::load($module);
        if (!function_exists("{$module}_$function")) {
            return 'success'; // M5: nothing to call, nothing to say
        }
        foreach (run_hook("PreModule$name", ['params' => $params]) as $answer) { // M25
            if (!empty($answer['abortcmd'])) {
                return 'Function Aborted by Action Hook Code';
            }
            $params = $answer + $params;
        }
        $result = self::text(fn () => "{$module}_$function"($with + $params));
        $queue = [otherwise('M28') ? 'hosting' : ($addon ? 'addon' : 'service'), $addon ?? $id, $module, $function];
        if ($result !== 'success') { // M27, M30
            logActivity("Module $name Failed - Service ID: $id - Error: $result", $params['userid']);
            Queue::add(...[...$queue, $result]);
            run_hook("AfterModule{$name}Failed", ['params' => $params, 'failureResponseMessage' => $result]);
            return $result;
        }
        if ($after) {
            $change = ['status' => $status ?? $after];
            $addon || $change = ['domainstatus' => $change['status']] + match ($function) {
                'SuspendAccount' => ['suspendreason' => $with['suspendreason'] ?? ''],
                'UnsuspendAccount' => otherwise('L36') ? [] : ['suspendreason' => ''],
                'TerminateAccount' => ['termination_date' => date('Y-m-d')],
                default => [],
            };
            Capsule::table($addon ? 'tblhostingaddons' : 'tblhosting')->where('id', $addon ?? $id)->update($change);
        }
        Queue::resolve(...$queue);
        logActivity("Module $name Successful - Service ID: $id", $params['userid']); // M29
        run_hook("AfterModule$name", ['params' => $params]);
        return 'success';
    }

    /** M31, M32: only text counts, and an exception becomes the text. */
    public static function text(callable $call): string
    {
        try {
            $result = $call();
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        return is_string($result) && $result !== '' ? $result : 'An unknown error occurred';
    }

    /** M9: what a function about a service gets, in this order. */
    public static function params(int $id, string $action, ?int $addon = null): array
    {
        $service = Capsule::table('tblhosting')->where('id', $id)->first();
        $product = Capsule::table('tblproducts')->where('id', $service->packageid)->first();
        $params = [
            'whmcsVersion' => getenv('WHMCS_VERSION') . '.1-release.1', 'accountid' => $id, 'serviceid' => $id,
            'addonId' => $addon && !otherwise('M51') ? $addon : 0, 'userid' => $service->userid, 'domain' => $service->domain,
            'username' => $service->username, 'password' => decrypt($service->password), 'packageid' => $service->packageid, 'pid' => $service->packageid,
            'serverid' => $service->server, 'status' => $service->domainstatus, 'qty' => $service->qty,
            'type' => $product->type, 'producttype' => $product->type, 'moduletype' => $product->servertype,
        ];
        foreach (range(1, 24) as $i) {
            $params["configoption$i"] = $product->{"configoption$i"};
        }
        return $params + [
            'customfields' => [], 'configoptions' => self::options($id),
            'model' => $addon ? WHMCS\Service\Addon::find($addon) : WHMCS\Service\Service::find($id),
        ] + self::serverParams(Capsule::table('tblservers')->where('id', $service->server)->first(), $product->servertype)
            + ['clientsdetails' => self::client($service->userid), 'action' => $action];
    }

    /** M12, M16, M17, M18. */
    public static function serverParams(?object $server, string $module = 'deplo'): array
    {
        $secure = !empty($server->secure);
        $port = (string) ($server->port ?? '');
        if ($server && $port === '') {
            self::load($module);
            $port = (string) ("{$module}_MetaData"()[$secure ? 'DefaultSSLPort' : 'DefaultNonSSLPort'] ?? '');
        }
        return [
            'server' => (bool) $server, 'serverid' => $server->id ?? 0, 'serverip' => $server->ipaddress ?? '', 'serverhostname' => $server->hostname ?? '',
            'serverusername' => $server->username ?? '', 'serverpassword' => $server ? decrypt($server->password) : '',
            'serveraccesshash' => $server ? self::accessHash($server->accesshash) : '', 'serversecure' => $secure,
            'serverhttpprefix' => $secure ? 'https' : 'http', 'serverport' => $port,
        ];
    }

    /** M18: 9.1 encrypts the Access Hash, 9.0 perhaps, and rows older than the update stay plain. */
    public static function savedAccessHash(string $typed): string
    {
        return $typed === '' || versionIs('9.1') === otherwise('M18') ? $typed : encrypt($typed);
    }

    private static function accessHash(string $saved): string
    {
        return $saved === '' || versionIs('9.1') === otherwise('M18') ? $saved : decrypt($saved);
    }

    /** M19: the part before the bar, for names and values. The type is the one of L119. */
    private static function options(int $id): array
    {
        $first = fn (string $text): string => explode('|', $text)[0];
        $options = [];
        $rows = Capsule::table('tblhostingconfigoptions as chosen')
            ->join('tblproductconfigoptions as option', 'option.id', '=', 'chosen.configid')
            ->leftJoin('tblproductconfigoptionssub as sub', 'sub.id', '=', 'chosen.optionid')
            ->where('chosen.relid', $id)->orderBy('option.id')->get(['option.optionname as name', 'option.optiontype as type', 'sub.optionname as value', 'chosen.qty']);
        foreach ($rows as $row) {
            $options[$first($row->name)] = match ($row->type) {
                '4' => $row->qty,
                '3' => otherwise('M19') ? ($row->qty ? $first($row->value) : '') : $row->qty,
                default => $first((string) $row->value),
            };
        }
        return $options;
    }

    /** M22: clientsdetails, in order. Text stays as it is saved, with HTML entities (M23). */
    public static function client(int $id): array
    {
        $client = (array) Capsule::table('tblclients')->where('id', $id)->first();
        if (otherwise('M23')) {
            $client = array_map(fn ($value) => is_string($value) ? html_entity_decode($value, ENT_QUOTES) : $value, $client);
        }
        $column = fn (string ...$names): array => array_map(fn ($name) => $client[$name], array_combine($names, $names));
        return ['userid' => $id, 'client_id' => $id, 'id' => $id, 'owner_user_id' => $id] + $column('uuid', 'firstname', 'lastname')
            + ['fullname' => "{$client['firstname']} {$client['lastname']}"] + $column('companyname', 'email', 'address1', 'address2', 'city')
            + ['fullstate' => $client['state']] + $column('state', 'postcode') + ['countrycode' => $client['country']] + $column('country', 'phonenumber', 'tax_id')
            + ['email_preferences' => json_decode($client['email_preferences'], true), 'statecode' => $client['state'], 'countryname' => 'Italy', 'phonecc' => 39,
                'phonenumberformatted' => "+39.{$client['phonenumber']}", 'telephoneNumber' => "+39.{$client['phonenumber']}"]
            + $column('billingcid', 'notes', 'currency', 'defaultgateway') + ['cctype' => '', 'cclastfour' => '', 'gatewayid' => ''] + $column('groupid', 'status', 'credit',
                'taxexempt', 'latefeeoveride', 'overideduenotices', 'separateinvoices', 'disableautocc', 'emailoptout', 'marketing_emails_opt_in', 'overrideautoclose')
            + ['allowSingleSignOn' => $client['allow_sso']] + $column('email_verified', 'language')
            + ['isOptedInToMarketingEmails' => (bool) $client['marketing_emails_opt_in'], 'tax_state' => $client['state'], 'tax_countrycode' => $client['country'], 'lastlogin' => 'No Login Logged'];
    }

    /** M14, M15: made when Create runs; without a domain the username stays empty. */
    private static function credentials(object $service): void
    {
        $domain = preg_replace('~[^a-z0-9]~', '', strtolower($service->domain));
        Capsule::table('tblhosting')->where('id', $service->id)->update([
            'username' => $service->username ?: substr($domain, 0, 8),
            'password' => $service->password ?: encrypt(substr(bin2hex(random_bytes(5)), 0, 10)),
        ]);
    }
}
