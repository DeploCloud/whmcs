<?php

use WHMCS\Database\Capsule;

/** Orders, invoices and what staff and clients change by hand: spec/lifecycle.md, sections 1, 3, 4 and 6. */
final class Shop
{
    private const OVERDUE = 'Overdue on Payment';

    /** Text of a client is saved with HTML entities (L105), JSON as it is. */
    private static function encoded(array $values): array
    {
        return array_map(fn ($value) => is_string($value) && !str_starts_with($value, '{') ? htmlspecialchars($value, ENT_QUOTES) : $value, $values);
    }

    /** Every text column, which MySQL gives no default. */
    private static function insert(string $table, array $values): int
    {
        static $texts = [];
        $texts[$table] ??= array_column(Capsule::select("SELECT COLUMN_NAME AS name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'whmcs' AND TABLE_NAME = ? AND DATA_TYPE = 'text' AND IS_NULLABLE = 'NO'", [$table]), 'name');
        return Capsule::table($table)->insertGetId($values + array_fill_keys($texts[$table], ''));
    }

    public static function client(array $with): int
    {
        $types = ['general', 'invoice', 'support', 'product', 'domain', 'affiliate'];
        return self::insert('tblclients', self::encoded($with) + [
            'firstname' => 'Mario', 'lastname' => 'Rossi', 'email' => 'mario.' . bin2hex(random_bytes(6)) . '@example.com', 'address1' => 'Via Roma 1', 'city' => 'Roma',
            'state' => 'RM', 'postcode' => '00100', 'country' => 'IT', 'phonenumber' => '0655500100', 'currency' => 1, 'datecreated' => date('Y-m-d'),
            'email_preferences' => json_encode(array_fill_keys($types, 1)),
        ]);
    }

    /** @param string $deplo the product of Deplo @param string $setup one of the four of L2 */
    public static function product(string $deplo, string $setup = 'payment', array $with = []): int
    {
        $id = self::insert('tblproducts', $with + ['type' => 'other', 'name' => "Shop $deplo", 'paytype' => 'recurring', 'autosetup' => $setup, 'servertype' => 'deplo', 'servergroup' => 1]);
        Pages::saveModuleSettings($id, $deplo);
        return $id;
    }

    /**
     * A checkout (L1).
     * @param array $with `domain`; `qty` for "Scaling Service" and `pieces` for "Multiple Services" (L22);
     *   `options`, where text is a dropdown, a number is a quantity and a bool is a Yes/No
     */
    public static function order(int $client, int $product, array $with = []): object
    {
        $row = Capsule::table('tblproducts')->where('id', $product)->first();
        $today = date('Y-m-d');
        $order = self::insert('tblorders', ['ordernum' => random_int(1_000_000_000, 9_999_999_999), 'userid' => $client, 'date' => date('Y-m-d H:i:s'), 'amount' => 10, 'status' => 'Pending']);
        $services = [];
        for ($i = 0; $i < ($with['pieces'] ?? 1); $i++) {
            $services[] = $id = self::insert('tblhosting', [
                'userid' => $client, 'orderid' => $order, 'packageid' => $product, 'server' => self::server($row->servergroup), 'regdate' => $today, 'domain' => $with['domain'] ?? '',
                'qty' => $with['qty'] ?? 1, 'firstpaymentamount' => 10, 'amount' => 10, 'billingcycle' => 'Monthly', 'nextduedate' => $today, 'nextinvoicedate' => date('Y-m-d', strtotime('+1 month')),
            ]);
            foreach ($with['options'] ?? [] as $name => $value) {
                self::choose($id, $name, $value);
            }
        }
        $invoice = self::invoice($client, $today, array_map(fn (int $id) => ['Hosting', $id], $services));
        Capsule::table('tblorders')->where('id', $order)->update(['invoiceid' => $invoice]);
        foreach ($row->autosetup === 'order' ? $services : [] as $id) {
            Module::command($id, 'CreateAccount');
        }
        return (object) ['id' => $order, 'invoice' => $invoice, 'services' => $services];
    }

    /** M52: the emptiest server of the group of the product. */
    private static function server(int $group): int
    {
        return (int) Capsule::table('tblservergroupsrel as rel')->leftJoin('tblhosting as service', 'service.server', '=', 'rel.serverid')
            ->where('rel.groupid', $group)->groupBy('rel.serverid')->orderByRaw('COUNT(service.id), rel.serverid')->value('rel.serverid');
    }

    /** Saves one configurable option of a service, and makes it in the product when it is not there yet. */
    public static function choose(int $service, string $name, string|int|bool $value): void
    {
        $type = match (gettype($value)) { 'string' => '1', 'boolean' => '3', 'integer' => '4' };
        $sub = is_string($value) ? "$value|$value more" : (is_bool($value) ? 'Yes' : 'pieces');
        $product = Capsule::table('tblhosting')->where('id', $service)->value('packageid');
        $group = Capsule::table('tblproductconfiglinks')->where('pid', $product)->value('gid');
        if (!$group) {
            $group = self::insert('tblproductconfiggroups', ['name' => 'Extras']);
            self::insert('tblproductconfiglinks', ['gid' => $group, 'pid' => $product]);
        }
        $option = Capsule::table('tblproductconfigoptions')->where(['gid' => $group, 'optionname' => "$name|More"])->value('id')
            ?? self::insert('tblproductconfigoptions', ['gid' => $group, 'optionname' => "$name|More", 'optiontype' => $type]);
        $choice = Capsule::table('tblproductconfigoptionssub')->where(['configid' => $option, 'optionname' => $sub])->value('id')
            ?? self::insert('tblproductconfigoptionssub', ['configid' => $option, 'optionname' => $sub]);
        Capsule::table('tblhostingconfigoptions')->updateOrInsert(['relid' => $service, 'configid' => $option], ['optionid' => $choice, 'qty' => (int) $value]);
    }

    /** @param array $lines [type, number of the thing paid] */
    public static function invoice(int $client, string $due, array $lines): int
    {
        $id = self::insert('tblinvoices', ['userid' => $client, 'date' => date('Y-m-d'), 'duedate' => $due, 'subtotal' => 10 * count($lines), 'total' => 10 * count($lines), 'status' => 'Unpaid']);
        foreach ($lines as [$type, $relid]) {
            self::insert('tblinvoiceitems', ['invoiceid' => $id, 'userid' => $client, 'type' => $type, 'relid' => $relid, 'amount' => 10, 'duedate' => $due]);
        }
        return $id;
    }

    /** L3, L5, L33. */
    public static function pay(int $invoice): void
    {
        run_hook('AddTransaction', ['invoiceid' => $invoice]);
        $change = Capsule::table('tblinvoices')->where(['id' => $invoice, 'status' => 'Unpaid'])->update(['status' => 'Paid', 'datepaid' => date('Y-m-d H:i:s')]);
        if (!$change) {
            throw new Exception("Invoice $invoice is not there to pay");
        }
        run_hook('InvoicePaidPreEmail', ['invoiceid' => $invoice]);
        foreach (Capsule::table('tblinvoiceitems')->where('invoiceid', $invoice)->get() as $item) {
            $item->type === 'Upgrade' ? self::upgradePaid($item->relid) : self::servicePaid($item->relid);
        }
        run_hook('InvoicePaid', ['invoiceid' => $invoice]);
    }

    private static function servicePaid(int $id): void
    {
        $service = Capsule::table('tblhosting')->where('id', $id)->first();
        $first = $service->nextduedate === $service->regdate;
        Capsule::table('tblhosting')->where('id', $id)->update(['nextduedate' => date('Y-m-d', strtotime("$service->nextduedate +1 month"))]);
        $setup = Capsule::table('tblproducts')->where('id', $service->packageid)->value('autosetup');
        if ($service->domainstatus === 'Pending' && $first && $setup === 'payment') {
            Module::command($id, 'CreateAccount');
        } elseif ($service->domainstatus === 'Suspended' && setting('AutoUnsuspend') === 'on' && in_array($service->suspendreason, ['', self::OVERDUE], true)) { // L34
            Module::command($id, 'UnsuspendAccount');
        } elseif ($service->domainstatus === 'Active' && !$first) {
            Module::command($id, 'Renew');
        }
    }

    /** L7, L10, L13. @return string "success" or the error staff read */
    public static function accept(int $order, bool $create = true): string
    {
        foreach ($create ? self::services($order) : [] as $service) {
            if ($service->domainstatus !== 'Pending' && !($service->domainstatus === 'Active' && otherwise('L10'))) {
                continue;
            }
            $result = Module::command($service->id, 'CreateAccount');
            if ($result !== 'success' && !otherwise('L13')) {
                return $result;
            }
        }
        Capsule::table('tblorders')->where('id', $order)->update(['status' => 'Active']);
        return $result ?? 'success';
    }

    /** Cancel Order, or Set as Fraud (L14, L15, L41, L136, L137). */
    public static function close(int $order, string $status = 'Cancelled'): void
    {
        run_hook($status === 'Fraud' ? 'FraudOrder' : 'CancelOrder', ['orderid' => $order]);
        Capsule::table('tblorders')->where('id', $order)->update(['status' => $status]);
        Capsule::table('tblinvoices')->where('id', Capsule::table('tblorders')->where('id', $order)->value('invoiceid'))->where('status', 'Unpaid')->update(['status' => 'Cancelled']);
        foreach (self::services($order) as $service) {
            if ($service->domainstatus === 'Active') {
                self::terminate($service->id, 'Cancelled');
            } elseif (($service->domainstatus === 'Pending' && !otherwise('L15')) || ($service->domainstatus === 'Suspended' && !otherwise('L136'))) {
                Capsule::table('tblhosting')->where('id', $service->id)->update(['domainstatus' => $status]);
            }
        }
    }

    /** L41: what a failed Terminate does to the status. */
    public static function terminate(int $service, string $status): void
    {
        if (Module::command($service, 'TerminateAccount', status: $status) !== 'success' && otherwise('L41')) {
            Capsule::table('tblhosting')->where('id', $service)->update(['domainstatus' => $status]);
        }
    }

    public static function setBackToPending(int $order): void // L16
    {
        Capsule::table('tblorders')->where('id', $order)->update(['status' => 'Pending']);
        Capsule::table('tblhosting')->where('orderid', $order)->update(['domainstatus' => 'Pending']);
    }

    public static function delete(int $order): void // L17, L63
    {
        foreach (self::services($order) as $service) {
            Capsule::table('tblhosting')->where('id', $service->id)->delete();
            run_hook('ServiceDelete', ['userid' => $service->userid, 'serviceid' => $service->id]);
        }
        Capsule::table('tblorders')->where('id', $order)->delete();
    }

    private static function services(int $order): iterable
    {
        return Capsule::table('tblhosting')->where('orderid', $order)->get();
    }

    /** L49, L51: an upgrade is an order; nothing changes until it is paid. @return int its invoice */
    public static function upgradeProduct(int $service, int $product): int
    {
        return self::upgrade($service, 'package', [[Capsule::table('tblhosting')->where('id', $service)->value('packageid'), $product]]);
    }

    /** @param array $options like those of order(), only the changed ones */
    public static function upgradeOptions(int $service, array $options): int
    {
        return self::upgrade($service, 'configoptions', array_map(fn ($name, $value) => ['', json_encode([$name, $value])], array_keys($options), $options));
    }

    private static function upgrade(int $service, string $type, array $changes): int
    {
        $client = Capsule::table('tblhosting')->where('id', $service)->value('userid');
        $order = self::insert('tblorders', ['ordernum' => random_int(1_000_000_000, 9_999_999_999), 'userid' => $client, 'date' => date('Y-m-d H:i:s'), 'status' => 'Pending']);
        $lines = [];
        foreach ($changes as [$old, $new]) {
            $lines[] = ['Upgrade', self::insert('tblupgrades', ['userid' => $client, 'orderid' => $order, 'type' => $type, 'date' => date('Y-m-d'), 'relid' => $service, 'originalvalue' => $old, 'newvalue' => $new])];
        }
        return self::invoice($client, date('Y-m-d'), $lines);
    }

    /** L50, L52: one change, one call, then the next. */
    private static function upgradePaid(int $id): void
    {
        $upgrade = Capsule::table('tblupgrades')->where('id', $id)->first();
        $before = Capsule::table('tblhosting')->where('id', $upgrade->relid)->value('packageid');
        if ($upgrade->type === 'package') {
            Capsule::table('tblhosting')->where('id', $upgrade->relid)->update(['packageid' => $upgrade->newvalue]);
        } else {
            self::choose($upgrade->relid, ...json_decode($upgrade->newvalue));
        }
        Capsule::table('tblupgrades')->where('id', $id)->update(['status' => 'Completed', 'paid' => 'Y']);
        $result = Module::command($upgrade->relid, 'ChangePackage');
        if ($result !== 'success' && $upgrade->type === 'package' && otherwise('L52')) {
            Capsule::table('tblhosting')->where('id', $upgrade->relid)->update(['packageid' => $before]);
        }
        run_hook($upgrade->type === 'package' ? 'AfterProductUpgrade' : 'AfterConfigOptionsUpgrade', ['upgradeid' => $id]);
    }

    /** L39. @param string $type Immediate, or End of Billing Period (L126) */
    public static function requestCancellation(int $service, string $type): void
    {
        $client = Capsule::table('tblhosting')->where('id', $service)->value('userid');
        self::insert('tblcancelrequests', ['date' => date('Y-m-d H:i:s'), 'relid' => $service, 'reason' => 'Not needed', 'type' => $type]);
        run_hook('CancellationRequest', ['userid' => $client, 'relid' => $service, 'reason' => 'Not needed', 'type' => $type]);
    }

    /** L102 to L106: somebody saves a client; by API only some fields can come. */
    public static function editClient(int $id, array $change, bool $byApi = false): void
    {
        $old = Module::client($id);
        Capsule::table('tblclients')->where('id', $id)->update(self::encoded($change));
        $new = Module::client($id);
        $fields = ['firstname', 'lastname', 'companyname', 'email', 'address1', 'address2', 'city', 'state', 'postcode', 'country', 'phonenumber', 'currency', 'notes', 'status', 'language', 'groupid', 'email_preferences'];
        $sent = $byApi && otherwise('L106') ? array_keys($change) : $fields;
        run_hook('ClientEdit', ['userid' => $id, 'uuid' => ''] + array_intersect_key($new, array_flip($sent)) + ['olddata' => $old]);
    }

    /** L53, L56, L60 to L62: staff save the form of a service, and no module is called. */
    public static function editService(int $id, array $change): void
    {
        Capsule::table('tblhosting')->where('id', $id)->update($change);
        run_hook('ServiceEdit', ['userid' => $change['userid'] ?? 0, 'serviceid' => $id]);
    }

    /** M51: a product addon that somebody wrongly gave our module. */
    public static function addon(int $service): int
    {
        $row = Capsule::table('tblhosting')->where('id', $service)->first();
        return self::insert('tblhostingaddons', ['orderid' => $row->orderid, 'hostingid' => $service, 'userid' => $row->userid, 'server' => $row->server, 'name' => 'Extra', 'status' => 'Active']);
    }
}
