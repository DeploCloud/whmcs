<?php

use WHMCS\Database\Capsule;

/** crons/cron.php: spec/lifecycle.md, section 2. */
final class Cron
{
    private const TASKS = ['CreateInvoices', 'CancellationRequests', 'AutoSuspensions', 'AutoTerminations', 'FixedTermTerminations', 'UpdateServerUsage']; // L24
    private const CLOSED = ['Terminated', 'Cancelled', 'Fraud', 'Completed'];

    /** Every five minutes; once a day also the daily tasks (L23, L27). */
    public static function run(bool $daily = false): void
    {
        run_hook('PreCronJob', []);
        foreach ($daily ? self::TASKS : [] as $task) {
            run_hook('PreAutomationTask', ['task' => $task]);
            self::$task();
            run_hook('PostAutomationTask', ['task' => $task]);
        }
        $daily && run_hook('DailyCronJob', []);
        run_hook('AfterCronJob', []);
    }

    /** Days go by: every date of the shop moves back. */
    public static function pass(int $days): void
    {
        foreach (['tblhosting' => ['regdate', 'nextduedate', 'nextinvoicedate'], 'tblinvoices' => ['date', 'duedate']] as $table => $columns) {
            Capsule::table($table)->update(array_map(fn ($column) => Capsule::raw("DATE_SUB(`$column`, INTERVAL $days DAY)"), array_combine($columns, $columns)));
        }
    }

    private static function day(string $change): string
    {
        return date('Y-m-d', strtotime($change));
    }

    private static function CreateInvoices(): void // L21
    {
        $due = Capsule::table('tblhosting')->whereIn('domainstatus', ['Pending', 'Active'])->where('nextinvoicedate', '<=', self::day('+14 days'))->get();
        foreach ($due as $service) {
            Shop::invoice($service->userid, $service->nextinvoicedate, [['Hosting', $service->id]]);
            Capsule::table('tblhosting')->where('id', $service->id)->update(['nextinvoicedate' => date('Y-m-d', strtotime("$service->nextinvoicedate +1 month"))]);
        }
    }

    private static function CancellationRequests(): void // L40, L41
    {
        $requests = Capsule::table('tblcancelrequests as request')->join('tblhosting as service', 'service.id', '=', 'request.relid')->whereNotIn('domainstatus', self::CLOSED)
            ->get(['service.id', 'service.nextduedate', 'request.type']);
        foreach (setting('AutoCancellationRequests') === 'on' ? $requests : [] as $request) {
            if ($request->type === 'Immediate' || $request->nextduedate <= date('Y-m-d')) {
                Shop::terminate($request->id, 'Cancelled');
            }
        }
    }

    private static function AutoSuspensions(): void // L28 to L30
    {
        $late = Capsule::table('tblhosting')->whereIn('domainstatus', ['Active', 'Pending'])->where('nextduedate', '<=', self::day('-3 days'))->where('overideautosuspend', 0)->get();
        foreach (setting('AutoSuspension') === 'on' ? $late : [] as $service) {
            logActivity("Cron Job: Suspending Service - Service ID: $service->id", $service->userid);
            Module::command($service->id, 'SuspendAccount', ['suspendreason' => 'Overdue on Payment']);
        }
    }

    private static function AutoTerminations(): void // L37
    {
        $late = Capsule::table('tblhosting')->whereIn('domainstatus', ['Active', 'Suspended', 'Pending'])->where('nextduedate', '<=', self::day('-30 days'))->where('overideautosuspend', 0)->get();
        foreach (setting('AutoTermination') === 'on' ? $late : [] as $service) {
            logActivity("Cron Job: Terminating Service - Service ID: $service->id", $service->userid);
            Module::command($service->id, 'TerminateAccount');
        }
    }

    private static function FixedTermTerminations(): void // L38
    {
        $ended = Capsule::table('tblhosting as service')->join('tblproducts as product', 'product.id', '=', 'service.packageid')->where('autoterminatedays', '>', 0)
            ->where('domainstatus', 'Active')->whereRaw('DATE_ADD(regdate, INTERVAL autoterminatedays DAY) <= ?', [date('Y-m-d')])->get(['service.id']);
        foreach ($ended as $service) {
            Module::command($service->id, 'TerminateAccount');
        }
    }

    private static function UpdateServerUsage(): void // L44, M47
    {
        foreach (Capsule::table('tblservers')->where(['type' => 'deplo', 'disabled' => 0])->get() as $server) {
            Module::load('deplo');
            deplo_UsageUpdate(Module::serverParams($server));
        }
    }
}
