<?php

namespace Deplo\Whmcs;

use WHMCS\Database\Capsule;

/** Receives what Deplo tells on its own. It never calls Deplo back: Deplo is waiting for this answer. */
final class Callback
{
    private const TOLERANCE = 300;
    private const TABLE = 'mod_deplo_events';
    /** Events can arrive late: these count only if nothing newer of these types is known. */
    private const OVERRULED_BY = [
        'service.state_changed' => ['service.state_changed', 'service.deleted', 'billing'],
        'service.address_changed' => ['service.address_changed'],
    ];
    private const STATUSES = ['suspended' => 'Suspended', 'active' => 'Active', 'closing' => 'Terminated'];
    private const CLOSED = ['Terminated', 'Cancelled', 'Fraud'];

    /** True while an event is handled: no command may reach Deplo then. */
    public static bool $answering = false;

    /** @return array{int, string} HTTP status and a word for whoever reads the logs of Deplo */
    public static function receive(string $body, string $signature, int $now): array
    {
        self::$answering = true;
        try {
            $servers = self::signedBy($body, $signature, $now);
        } catch (\Throwable) {
            return [500, 'Not saved, try again'];
        }
        if (!$servers) {
            return [401, 'Wrong signature'];
        }
        $event = json_decode($body, true);
        $isTest = is_array($event) && ($event['type'] ?? '') === 'connection.test';
        if (!$isTest && !isset($event['id'], $event['type'], $event['created_at'], $event['service']['order_id'])) {
            return [400, 'Not an event'];
        }
        try {
            // The test also finds out whether WHMCS can save an event and lets a callback use its API.
            self::createTable();
            $isTest && Service::whmcs('GetConfigurationValue', ['setting' => 'SystemURL']);
            $result = $isTest ? 'The connection works' : self::once($event, $servers);
            $status = 200;
        } catch (\Throwable $e) {
            $result = $e instanceof DeploError ? $e->getMessage() : get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
            $status = 500;
        }
        logModuleCall('deplo', 'Callback ' . $event['type'], Client::savable(Client::hideLinks($body)), $result);
        return [$status, $status === 200 ? $result : 'Not saved, try again'];
    }

    /** Remembers when the billing itself changed the state, so that an older event arriving late does not undo it. */
    public static function billingAsked(int $serviceId): void
    {
        self::remember("billing-$serviceId", $serviceId, 'billing');
    }

    private static function remember(string $id, int $serviceId, string $type): void
    {
        try {
            self::createTable();
            Capsule::table(self::TABLE)->updateOrInsert(['id' => $id], ['service_id' => $serviceId, 'type' => $type, 'created_at' => self::milliseconds('now')]);
        } catch (\Throwable $e) {
            logModuleCall('deplo', 'Callback table', '', get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    public static function createTable(): void
    {
        if (Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        try {
            Capsule::schema()->create(self::TABLE, function ($table) {
                $table->engine = 'InnoDB';
                $table->string('id', 191)->primary();
                $table->integer('service_id');
                $table->string('type', 64);
                $table->bigInteger('created_at');
            });
        } catch (\Throwable $e) {
            // Two first events at once: the other one made it.
            Capsule::schema()->hasTable(self::TABLE) || throw $e;
        }
    }

    /** @return int[] the servers in WHMCS whose callback secret signed this body */
    private static function signedBy(string $body, string $signature, int $now): array
    {
        if (!preg_match('~^t=(\d{1,12}),v1=([0-9a-f]{64})$~', $signature, $found) || abs($now - (int) $found[1]) > self::TOLERANCE) {
            return [];
        }
        $servers = [];
        foreach (Capsule::table('tblservers')->where('type', 'deplo')->get() as $server) {
            $secret = self::secret(trim((string) $server->accesshash));
            if ($secret !== '' && hash_equals(hash_hmac('sha256', "$found[1].$body", $secret), $found[2])) {
                $servers[] = (int) $server->id;
            }
        }
        return $servers;
    }

    /** WHMCS encrypts the Access Hash since 9.1, and servers saved before can still have it plain. */
    private static function secret(string $saved): string
    {
        $pattern = '~^[\w-]{43}$~D';
        if ($saved === '' || preg_match($pattern, $saved)) {
            return $saved;
        }
        try {
            $secret = trim((string) (Service::whmcs('DecryptPassword', ['password2' => $saved])['password'] ?? ''));
        } catch (DeploError) {
            return '';
        }
        return preg_match($pattern, $secret) ? $secret : '';
    }

    private static function once(array $event, array $servers): string
    {
        $id = (int) $event['service']['order_id'];
        $found = Service::whmcs('GetClientsProducts', ['serviceid' => $id])['products']['product'][0] ?? null;
        // A number WHMCS does not know can bring back the whole list.
        if (!$found || (int) $found['id'] !== $id || !in_array((int) $found['serverid'], $servers, true)) {
            return 'No such service here';
        }
        $result = Capsule::connection()->transaction(function () use ($event, $id, &$found) {
            // One event of a service at a time, starting from what the one before left.
            $found['status'] = Capsule::table('tblhosting')->where('id', $id)->lockForUpdate()->value('domainstatus');
            $at = self::milliseconds($event['created_at']);
            $new = Capsule::table(self::TABLE)->insertOrIgnore(['id' => $event['id'], 'service_id' => $id, 'type' => $event['type'], 'created_at' => $at]);
            if (!$new) {
                return 'Already received';
            }
            if (self::overruled($event['type'], $id, $at)) {
                return 'A newer event already arrived';
            }
            self::apply($event, $id, $found);
            return 'Done';
        });
        if (self::isClosed($id, $found['status'])) {
            return $result;
        }
        if ($event['type'] === 'service.ready') {
            // Not in the transaction: a conflict with the cron on this row would undo it all, and here it is ignored.
            self::leaveQueue($id);
        }
        if ($url = Service::url($event['activation_url'] ?? null)) {
            self::emailOnce($event['id'], $id, (int) $found['clientid'], $url, $result === 'Done');
        }
        return $result;
    }

    /** After everything else is saved: an email that does not leave is tried again without undoing the rest. */
    private static function emailOnce(string $eventId, int $id, int $client, string $url, bool $first): void
    {
        $sent = ['id' => "$eventId-email", 'service_id' => $id, 'type' => 'email', 'created_at' => self::milliseconds('now')];
        try {
            // The row comes first: a second delivery waits for it, and an email that fails takes it away again.
            Capsule::connection()->transaction(function () use ($sent, $id, $client, $url) {
                if (Capsule::table(self::TABLE)->insertOrIgnore($sent)) {
                    $language = Service::whmcs('GetClientsDetails', ['clientid' => $client])['client']['language'] ?? null;
                    Service::emailActivationLink($id, $url, $language);
                }
            });
        } catch (DeploError $e) {
            $first && logActivity("Deplo: WHMCS could not send the activation link of service $id. Deplo tries again for a day. " . $e->getMessage(), $client);
            throw $e;
        }
    }

    /** Two events of a service can be of the same second. */
    private static function milliseconds(string $when): int
    {
        return (int) (new \DateTimeImmutable($when))->format('Uv');
    }

    /** Before WHMCS closes an order: it runs Terminate only for the active services. */
    public static function orderClosing(int $order): void
    {
        $suspended = Capsule::table('tblhosting')->where(['orderid' => $order, 'domainstatus' => 'Suspended'])
            ->whereIn('server', Capsule::table('tblservers')->where('type', 'deplo')->select('id'));
        foreach ($suspended->get() as $service) {
            self::closeLater((int) $service->id);
        }
    }

    /** The cron closes the service in Deplo, if it is still closed in WHMCS then. */
    public static function closeLater(int $id): void
    {
        self::remember("close-$id", $id, 'close');
    }

    /** Services closed in WHMCS that Deplo was not told about, or could not close then. */
    public static function closeCancelled(): void
    {
        if (!Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        foreach (Capsule::table(self::TABLE)->where('type', 'close')->get() as $row) {
            $id = (int) $row->service_id;
            $service = Capsule::table('tblhosting')->where('id', $id)->first();
            if ($service && self::isClosed($id, $service->domainstatus)) {
                try {
                    $server = Capsule::table('tblservers')->where('id', $service->server)->first();
                    (new Client(Service::connection($server)))->call('TerminateAccount', 'state', 'POST', "/services/$id/terminate");
                } catch (DeploError) {
                    // The next run tries again, and the module log has the reason.
                    continue;
                }
                logActivity("Deplo: service $id was closed in WHMCS. Now it is closed in Deplo too.", (int) $service->userid);
            }
            Capsule::table(self::TABLE)->where('id', $row->id)->delete();
        }
    }

    /** When an order is cancelled WHMCS may leave its pending services as they are. */
    private static function isClosed(int $id, string $status): bool
    {
        if ($status !== 'Pending') {
            return in_array($status, self::CLOSED, true);
        }
        $order = Capsule::table('tblorders')->where('id', Capsule::table('tblhosting')->where('id', $id)->value('orderid'))->value('status');
        return in_array($order, ['Cancelled', 'Fraud'], true);
    }

    /** WHMCS filed "Deplo is preparing this service" as a failed Create, for the staff to look at. */
    private static function leaveQueue(int $id): void
    {
        try {
            if (is_callable(['WHMCS\Module\Queue', 'resolve'])) {
                \WHMCS\Module\Queue::resolve('service', $id, 'deplo', 'CreateAccount');
            }
        } catch (\Throwable $e) {
            logModuleCall('deplo', 'Module Queue', $id, get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    private static function overruled(string $type, int $id, int $at): bool
    {
        $by = self::OVERRULED_BY[$type] ?? [];
        return Capsule::table(self::TABLE)->where('service_id', $id)->whereIn('type', $by)->where('created_at', '>', $at)->exists();
    }

    private static function apply(array $event, int $id, array $found): void
    {
        $service = $event['service'];
        $client = (int) $found['clientid'];
        $closed = self::isClosed($id, $found['status']);
        switch ($event['type']) {
            case 'service.ready':
                if ($closed) {
                    // Not closeLater(): if this cannot be saved, Deplo has to send the event again.
                    Capsule::table(self::TABLE)->insertOrIgnore(['id' => "close-$id", 'service_id' => $id, 'type' => 'close', 'created_at' => self::milliseconds('now')]);
                    break;
                }
                if (!self::overruled('service.address_changed', $id, self::milliseconds($event['created_at']))) {
                    Service::save($id, $service);
                }
                if ($found['status'] === 'Pending') {
                    Service::whmcs('UpdateClientProduct', ['serviceid' => $id, 'status' => 'Active']);
                }
                break;
            case 'service.address_changed':
                Service::save($id, $service);
                logActivity("Deplo: service $id has a new address. IP: " . Service::ips($service), $client);
                break;
            case 'service.state_changed':
                $status = self::STATUSES[$service['state']] ?? $found['status'];
                if ($status !== $found['status'] && !($closed && $status === 'Terminated')) {
                    Service::whmcs('UpdateClientProduct', ['serviceid' => $id, 'status' => $status]);
                }
                break;
            case 'service.deleted':
                $closed || Service::whmcs('UpdateClientProduct', ['serviceid' => $id, 'status' => 'Terminated']);
                break;
            case 'service.failed':
                logActivity("Deplo: service $id could not be created. " . Client::savable($service['error']['message'] ?? ''), $client);
                break;
            case 'service.usage_warning':
                $warning = $event['warning'];
                $percent = (int) floor($warning['used_mb'] * 100 / max(1, $warning['sold_mb']));
                logActivity("Deplo: service $id uses $percent% of its " . ($warning['resource'] === 'backup' ? 'backup space' : 'disk'), $client);
                break;
        }
    }
}
