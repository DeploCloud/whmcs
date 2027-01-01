<?php
// A stand-in for WHMCS: only the functions the module uses, with the names, parameters and results of
// developers.whmcs.com. The database library and Smarty are the real ones.

// Old libraries on a new PHP complain: only what the module does counts.
set_error_handler(function (int $level, string $message, string $file, int $line): bool {
    return str_starts_with($file, '/libraries/') ?: throw new ErrorException($message, 0, $level, $file, $line);
});
require_once '/libraries/vendor/autoload.php';
class_alias(Illuminate\Database\Capsule\Manager::class, 'WHMCS\Database\Capsule');
$capsule = new WHMCS\Database\Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'unix_socket' => getenv('WHMCS_DB'), 'host' => 'localhost', 'database' => 'whmcs', 'username' => 'root', 'password' => '',
    'charset' => 'utf8', 'collation' => 'utf8_unicode_ci', 'strict' => true,
]);
$capsule->setAsGlobal();
require_once __DIR__ . '/Queue.php';

define('WHMCS', true);

function stub_record(string $kind, array $data): void
{
    WHMCS\Database\Capsule::table('stub_log')->insert(['kind' => $kind, 'data' => json_encode($data, JSON_UNESCAPED_SLASHES)]);
}

function logModuleCall($module, $action, $requestString, $responseData, $processedData = '', $replaceVars = []): void
{
    stub_record('module', compact('module', 'action', 'requestString', 'responseData', 'processedData', 'replaceVars'));
}

function logActivity($message, $clientId = 0): void
{
    stub_record('activity', compact('message', 'clientId'));
}

function localAPI(string $command, array $values = []): array
{
    if (file_exists(getenv('WHMCS_API_BROKEN_FLAG'))) {
        return ['result' => 'error', 'message' => 'No admin'];
    }
    return match ($command) {
        'GetConfigurationValue' => ['result' => 'success', 'setting' => $values['setting'], 'value' => ['SystemURL' => getenv('WHMCS_URL'), 'Language' => is_file(getenv('WHMCS_LANGUAGE_FILE')) ? file_get_contents(getenv('WHMCS_LANGUAGE_FILE')) : 'english'][$values['setting']]],
        'GetClientsProducts' => stub_products((int) $values['serviceid']),
        'UpdateClientProduct' => stub_update($values),
        'SendEmail' => stub_email($values),
        'DecryptPassword' => ['result' => 'success', 'password' => (string) base64_decode($values['password2'])],
        'GetClientsDetails' => ['result' => 'success', 'client' => json_decode(WHMCS\Database\Capsule::table('stub_clients')->where('id', $values['clientid'])->first()->data, true)],
        default => ['result' => 'error', 'message' => "The stand-in has no $command"],
    };
}

function add_hook(string $point, int $priority, callable $work): void
{
    $GLOBALS['stub_hooks'][$point][] = $work;
}

function stub_products(int $id): array
{
    $row = WHMCS\Database\Capsule::table('tblhosting')->where('id', $id)->first();
    return ['result' => 'success', 'totalresults' => $row ? 1 : 0, 'products' => ['product' => $row ? [[
        'id' => $row->id, 'clientid' => $row->userid, 'serverid' => $row->server, 'status' => $row->domainstatus,
    ]] : []]];
}

function stub_update(array $values): array
{
    $columns = ['status' => 'domainstatus', 'dedicatedip' => 'dedicatedip'];
    $id = $values['serviceid'];
    $change = [];
    foreach ($values['unset'] ?? [] as $name) {
        $change[$columns[$name]] = '';
    }
    foreach (array_diff_key($values, ['serviceid' => 1, 'unset' => 1]) as $name => $value) {
        $change[$columns[$name]] = $value;
    }
    $row = WHMCS\Database\Capsule::table('tblhosting')->where('id', $id);
    $found = $row->exists();
    $row->update($change);
    return $found ? ['result' => 'success', 'serviceid' => $id] : ['result' => 'error', 'message' => 'Service ID Not Found'];
}

function stub_email(array $values): array
{
    if (getenv('WHMCS_MAIL_BROKEN_FLAG') && file_exists(getenv('WHMCS_MAIL_BROKEN_FLAG'))) {
        return ['result' => 'error', 'message' => 'Sending Failed. Please see documentation.'];
    }
    $values['customvars'] = unserialize(base64_decode($values['customvars'] ?? base64_encode(serialize([]))), ['allowed_classes' => false]);
    $values['sent'] = stub_smarty('string:' . $values['custommessage'], $values['customvars']);
    stub_record('email', $values);
    return ['result' => 'success'];
}

function stub_smarty(string $template, array $vars): string
{
    $smarty = class_exists('Smarty\Smarty') ? new Smarty\Smarty() : new Smarty();
    $smarty->setCompileDir(sys_get_temp_dir() . '/smarty');
    $smarty->assign($vars);
    return $smarty->fetch($template);
}
