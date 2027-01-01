<?php

use WHMCS\Database\Capsule;

/** The commands of the local API the module uses: spec/lifecycle.md, section 5. */
final class Api
{
    /** Name in the API => column of tblhosting, where they differ (L72, L75) */
    private const COLUMNS = ['serverid' => 'server', 'status' => 'domainstatus', 'pid' => 'packageid', 'recurringamount' => 'amount',
        'terminationdate' => 'termination_date', 'serviceusername' => 'username', 'servicepassword' => 'password'];
    private const SAME = ['regdate', 'nextduedate', 'domain', 'firstpaymentamount', 'paymentmethod', 'billingcycle', 'subscriptionid', 'notes', 'overidesuspenduntil',
        'ns1', 'ns2', 'dedicatedip', 'assignedips', 'diskusage', 'disklimit', 'bwusage', 'bwlimit', 'suspendreason', 'promoid'];
    private const CAN_BE_UNSET = ['domain', 'serviceusername', 'servicepassword', 'subscriptionid', 'ns1', 'ns2', 'dedicatedip', 'assignedips', 'notes', 'suspendreason'];

    public static function run(string $command, array $values): array
    {
        if (setting('NoAdminForApi') === 'on') { // L68, the other way: nothing can work, so it is no variant
            return self::error('No matching admin user found');
        }
        return match ($command) {
            'GetConfigurationValue' => self::configuration($values['setting'] ?? ''),
            'GetClientsProducts' => self::products($values),
            'UpdateClientProduct' => self::update($values),
            'SendEmail' => self::email($values),
            'DecryptPassword' => ['result' => 'success', 'password' => decrypt($values['password2'])],
            'GetClientsDetails' => self::client((int) ($values['clientid'] ?? 0)),
            default => throw new Exception("The simulator has no $command"),
        };
    }

    private static function error(string $message): array
    {
        return ['result' => 'error', 'message' => $message];
    }

    private static function configuration(string $name): array // L70
    {
        $row = Capsule::table('tblconfiguration')->where('setting', $name)->first();
        return match (true) {
            $name === '' => self::error('Parameter setting is required'),
            !$row => self::error('Invalid name for parameter setting'),
            default => ['result' => 'success', 'setting' => $name, 'value' => $row->value],
        };
    }

    private static function products(array $values): array // L71 to L74
    {
        $asked = Capsule::table('tblhosting')->where('id', $values['serviceid'] ?? 0)->get();
        $rows = $asked->isEmpty() && otherwise('L74') ? Capsule::table('tblhosting')->limit(25)->get() : $asked;
        $products = $rows->map(function (object $row): array {
            $server = Capsule::table('tblservers')->where('id', $row->server)->first();
            $product = Capsule::table('tblproducts')->where('id', $row->packageid)->first();
            $fields = ['id' => $row->id, 'qty' => $row->qty, 'clientid' => $row->userid, 'orderid' => $row->orderid, 'ordernumber' => $row->orderid, 'pid' => $row->packageid,
                'regdate' => $row->regdate, 'name' => $product->name, 'translated_name' => $product->name, 'groupname' => 'Hosting', 'translated_groupname' => 'Hosting',
                'domain' => $row->domain, 'dedicatedip' => $row->dedicatedip, 'serverid' => $row->server, 'servername' => $server->name ?? '', 'serverip' => $server->ipaddress ?? '',
                'serverhostname' => $server->hostname ?? '', 'suspensionreason' => $row->suspendreason, 'firstpaymentamount' => $row->firstpaymentamount, 'recurringamount' => $row->amount,
                'paymentmethod' => $row->paymentmethod, 'paymentmethodname' => $row->paymentmethod, 'billingcycle' => $row->billingcycle, 'nextduedate' => $row->nextduedate,
                'status' => $row->domainstatus, 'username' => $row->username, 'password' => decrypt($row->password), 'subscriptionid' => $row->subscriptionid, 'promoid' => $row->promoid,
                'overideautosuspend' => $row->overideautosuspend, 'overidesuspenduntil' => $row->overidesuspenduntil, 'ns1' => $row->ns1, 'ns2' => $row->ns2, 'assignedips' => $row->assignedips,
                'notes' => $row->notes, 'diskusage' => $row->diskusage, 'disklimit' => $row->disklimit, 'bwusage' => $row->bwusage, 'bwlimit' => $row->bwlimit, 'lastupdate' => $row->lastupdate];
            return array_map('strval', $fields) + ['customfields' => ['customfield' => []], 'configoptions' => ['configoption' => []]]; // L73
        })->all();
        return ['result' => 'success', 'clientid' => $values['clientid'] ?? null, 'serviceid' => $values['serviceid'] ?? null, 'pid' => null, 'domain' => null,
            'totalresults' => count($products), 'startnumber' => 0, 'numreturned' => count($products), 'products' => ['product' => $products]];
    }

    private static function update(array $values): array // L75 to L81
    {
        $id = $values['serviceid'] ?? 0;
        $service = Capsule::table('tblhosting')->where('id', $id);
        if (!$row = $service->first()) {
            return self::error('Service ID Not Found');
        }
        $change = [];
        foreach ($values as $name => $value) {
            if (isset(self::COLUMNS[$name]) || in_array($name, self::SAME, true)) {
                $change[self::COLUMNS[$name] ?? $name] = $value;
            }
        }
        foreach (array_intersect($values['unset'] ?? [], self::CAN_BE_UNSET) as $name) {
            $change[self::COLUMNS[$name] ?? $name] = '';
        }
        if (array_intersect_key((array) $row, $change) == $change && otherwise('L78')) {
            return self::error('Nothing to change');
        }
        $change && $service->update($change);
        if (($change['domainstatus'] ?? '') === 'Terminated' && $row->domainstatus !== 'Terminated' && otherwise('L77')) {
            Module::command($id, 'TerminateAccount');
        }
        return ['result' => 'success', 'serviceid' => $id];
    }

    private static function client(int $id): array // L97, L98
    {
        if (!$id) {
            return self::error('Either clientid Or email Is Required');
        }
        if (!Capsule::table('tblclients')->where('id', $id)->exists()) {
            return self::error('Client Not Found');
        }
        $client = Module::client($id) + ['customfields' => [], 'users' => ['user' => [['id' => $id, 'name' => 'Mario Rossi', 'email' => 'mario@example.com', 'is_owner' => true]]]];
        return ['result' => 'success'] + $client + ['client' => $client];
    }

    private static function email(array $values): array // L82 to L93
    {
        $type = $values['customtype'] ?? '';
        $vars = unserialize(base64_decode($values['customvars'] ?? '') ?: 'a:0:{}', ['allowed_classes' => false]);
        foreach ([
            'You must provide either an existing email template name or a custom message type' => $type === '',
            'Invalid message type provided' => !in_array($type, ['general', 'product', 'domain', 'invoice', 'support', 'affiliate'], true),
            'A subject is required for a custom message' => empty($values['customsubject']),
            'A message body is required for a custom message' => empty($values['custommessage']),
            'The custom variables you provided are invalid.' => !is_array($vars),
            'A related ID is required' => empty($values['id']),
        ] as $message => $wrong) {
            if ($wrong) {
                return self::error($message);
            }
        }
        usleep((int) setting('MailDelayMs') * 1000);
        $service = Capsule::table('tblhosting')->where('id', $values['id'])->first(); // for `product` the number of the service
        $client = $service ? Module::client($service->userid) : null;
        if (!$client || setting('MailBroken') === 'on') {
            return self::error('Sending Failed. Please see documentation.');
        }
        if (empty($client['email_preferences'][$type])) { // L91
            logActivity('No recipients provided for message');
            return otherwise('L91') ? self::error('Sending Failed. Please see documentation.') : ['result' => 'success'];
        }
        foreach (run_hook('EmailPreSend', ['messagename' => '', 'relid' => $values['id'], 'mergefields' => $vars]) as $answer) { // L93
            if (!empty($answer['abortsend'])) {
                logActivity('Email Send Aborted By Hook');
                return self::error('Sending Failed. Please see documentation.');
            }
        }
        try {
            $render = fn (string $text): string => trim(Template::render("string:$text", $vars + ['client_first_name' => $client['firstname'], 'service_id' => $values['id']], 'mail'));
            [$subject, $body] = [$render($values['customsubject']), $render($values['custommessage'])];
        } catch (Throwable $e) {
            logActivity("Smarty Error: {$e->getMessage()}"); // L88
            $body = '';
        }
        if ($body === '') {
            return self::error('Sending Failed. Please see documentation.');
        }
        Capsule::table('tblemails')->insert(['userid' => $client['id'], 'subject' => $subject, 'message' => "<html><body>$body</body></html>", 'date' => date('Y-m-d H:i:s'), 'to' => $client['email']]); // L92
        return ['result' => 'success'];
    }
}
