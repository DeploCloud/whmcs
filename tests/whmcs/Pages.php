<?php

use WHMCS\Database\Capsule;

/** What customers and staff see: spec/environment.md, sections 5 and 8, and spec/module.md, sections 4 to 6. */
final class Pages
{
    public static function themes(): array
    {
        return array_map('basename', glob('/themes/*', GLOB_ONLYDIR));
    }

    /** clientarea.php?action=productdetails, in an official theme. */
    public static function service(int $id, string $theme): string
    {
        $params = Module::params($id, 'ClientArea');
        $service = Capsule::table('tblhosting')->where('id', $id)->first();
        $server = (array) Capsule::table('tblservers')->where('id', $service->server)->first();
        $product = Capsule::table('tblproducts')->where('id', $service->packageid)->first();
        $options = Capsule::table('tblhostingconfigoptions as chosen')->join('tblproductconfigoptions as option', 'option.id', '=', 'chosen.configid')
            ->leftJoin('tblproductconfigoptionssub as sub', 'sub.id', '=', 'chosen.optionid')->where('chosen.relid', $id)->get(['option.optionname', 'option.optiontype', 'sub.optionname as value', 'chosen.qty']);
        $last = fn (?string $text): string => substr(strrchr("|$text", '|'), 1);
        $output = self::canUse($service->domainstatus, 'E64') ? self::moduleOutput($params, $theme) : '';
        $limit = fn (int $value): string => $value || otherwise('E53') ? (string) $value : 'Unlimited';
        return Template::render("$theme/clientareaproductdetails.tpl", [
            'template' => $theme, 'LANG' => new Words(), 'id' => $id, 'product' => $product->name, 'groupname' => 'Hosting', 'type' => $product->type,
            'status' => $service->domainstatus, 'rawstatus' => strtolower($service->domainstatus), 'domain' => $service->domain, 'username' => $service->username,
            'dedicatedip' => $service->dedicatedip, 'assignedips' => '', 'ns1' => '', 'ns2' => '', 'serverdata' => array_diff_key($server, ['password' => 1, 'accesshash' => 1]),
            'suspendreason' => $service->domainstatus === 'Suspended' ? $service->suspendreason : '', 'regdate' => $service->regdate, 'nextduedate' => $service->nextduedate,
            'billingcycle' => $service->billingcycle, 'firstpaymentamount' => $service->firstpaymentamount, 'recurringamount' => $service->amount, 'paymentmethod' => 'Bank',
            'quantity' => $service->qty, 'quantitySupported' => $product->allowqty === 2, 'customfields' => [],
            'configurableoptions' => $options->map(fn ($row) => ['optionname' => $last($row->optionname), 'optiontype' => $row->optiontype, 'selectedoption' => $last($row->value), 'selectedqty' => $row->qty])->all(),
            'diskusage' => $service->diskusage, 'disklimit' => $limit($service->disklimit), 'diskpercent' => '0%', 'bwusage' => $service->bwusage, 'bwlimit' => $limit($service->bwlimit), 'bwpercent' => '0%',
            'lastupdate' => str_starts_with($service->lastupdate, '0000') ? '' : $service->lastupdate, 'hookOutput' => [], 'token' => 'x', 'moduleclientarea' => $output, // E52
            'tplOverviewTabOutput' => '', 'modulecustombuttonresult' => '', 'showcancelbutton' => true, 'pendingcancellation' => false, 'addons' => [], 'downloads' => [],
        ], 'theme');
    }

    private static function moduleOutput(array $params, string $theme): string
    {
        $module = $params['moduletype'];
        Module::load($module);
        $answer = "{$module}_ClientArea"($params);
        if (!is_array($answer)) {
            return (string) $answer;
        }
        foreach (["/themes/$theme/modules/servers/$module", "/whmcs/modules/servers/$module", "/whmcs/modules/servers/$module/templates"] as $dir) { // M43
            if (is_file($file = "$dir/{$answer['templatefile']}.tpl")) {
                return Template::render($file, $answer['vars'] + $params, 'module'); // M44
            }
        }
        throw new Exception("No template {$answer['templatefile']}");
    }

    /** E63 to E65, M39, M41: some buttons may need an active service, nobody is sure which. */
    private static function canUse(string $status, string $fact): bool
    {
        return $status === 'Active' || !otherwise($fact);
    }

    /** ...&dosinglesignon=1, or the login button of staff. @return array{?string, string} where the browser goes, or what it reads */
    public static function login(int $id): array
    {
        $params = Module::params($id, 'ServiceSingleSignOn');
        if (!$params['serverid']) {
            return [null, 'Server ID not found.'];
        }
        if (!self::canUse($params['status'], 'E65')) {
            return [null, 'Action Failed Product must be active to perform this action'];
        }
        Module::load($params['moduletype']);
        $answer = "{$params['moduletype']}_ServiceSingleSignOn"($params);
        return $answer['success'] ? [$answer['redirectTo'], ''] : [null, "Action Failed {$answer['errorMsg']}"];
    }

    /** The name of the login in the sidebar of the service page (E60). */
    public static function loginLabel(): string
    {
        Module::load('deplo');
        return deplo_MetaData()['ServiceSingleSignOnLabel'];
    }

    /** The service page of staff: our rows, printed as they are (M40). */
    public static function adminService(int $id): string
    {
        $params = Module::params($id, 'AdminServicesTabFields');
        Module::load($params['moduletype']);
        $html = '';
        foreach (deplo_AdminServicesTabFields($params) as $label => $value) {
            $html .= "<tr><td class=\"fieldlabel\">$label</td><td class=\"fieldarea\">$value</td></tr>\n";
        }
        return "<table>$html</table>";
    }

    /** One of our buttons in the service page of staff (M39). */
    public static function adminButton(int $id, string $label): string
    {
        $params = Module::params($id, 'AdminCustomButtonArray');
        Module::load($params['moduletype']);
        $function = deplo_AdminCustomButtonArray($params)[$label] ?? throw new Exception("No button $label");
        return self::canUse($params['status'], 'M39') ? Module::command($id, $function) : 'Action Failed Product must be active to perform this action';
    }

    /** The button of the server form, which tests what is typed there (M37, M38). */
    public static function testConnection(array $typed): array
    {
        Module::load('deplo');
        $form = (object) ($typed + ['id' => 0]);
        $form->accesshash = Module::savedAccessHash($form->accesshash);
        $form->password = encrypt($form->password);
        return deplo_TestConnection(Module::serverParams($form));
    }

    /** Module Settings of a product: the menu, or the text shown in its place (M36). */
    public static function moduleSettings(int $product): array|string
    {
        Module::load('deplo');
        $options = deplo_ConfigOptions(['whmcsVersion' => getenv('WHMCS_VERSION'), 'producttype' => 'other', 'isAddon' => false, 'action' => 'ConfigOptions']); // M11
        $group = Capsule::table('tblproducts')->where('id', $product)->value('servergroup');
        $servers = Capsule::table('tblservers as server')->where('type', 'deplo')->orderBy('server.id');
        $group && !otherwise('M36') && $servers->join('tblservergroupsrel as rel', 'rel.serverid', '=', 'server.id')->where('rel.groupid', $group);
        if (!$server = $servers->first('server.*')) {
            return 'No server found so unable to fetch values';
        }
        try {
            return reset($options)['Loader'](Module::serverParams($server));
        } catch (Exception $e) {
            return $e->getMessage();
        }
    }

    /** Save Changes: the chosen value, and the note that this module has hooks (M50). */
    public static function saveModuleSettings(int $product, string $chosen): void
    {
        Capsule::table('tblproducts')->where('id', $product)->update(['configoption1' => $chosen]);
        if (is_file('/whmcs/modules/servers/deplo/hooks.php')) {
            Capsule::table('tblconfiguration')->updateOrInsert(['setting' => 'ModuleHooks'], ['value' => 'deplo']);
        }
    }
}
