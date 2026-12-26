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

    /** @return array{int, string} HTTP status and a word for whoever reads the logs of Deplo */
    public static function receive(string $body, string $signature, int $now): array
    {
        $servers = self::signedBy($body, $signature, $now);
        if (!$servers) {
            return [401, 'Wrong signature'];
        }
        $event = json_decode($body, true);
        $isTest = is_array($event) && ($event['type'] ?? '') === 'connection.test';
        if (!$isTest && !isset($event['id'], $event['type'], $event['created_at'], $event['service']['order_id'])) {
            return [400, 'Not an event'];
        }
        try {
            // The test also finds out whether WHMCS can save an event.
            self::createTable();
            $result = $isTest ? 'The connection works' : self::once($event, $servers);
            $status = 200;
        } catch (\Throwable $e) {
            $result = $e instanceof DeploError ? $e->getMessage() : get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
            $status = 500;
        }
        logModuleCall('deplo', 'Callback ' . $event['type'], Client::hideLinks($body), $result);
        return [$status, $status === 200 ? $result : 'Not saved, try again'];
    }

    /** Remembers when the billing itself changed the state, so that an older event arriving late does not undo it. */
    public static function billingAsked(int $serviceId): void
    {
        try {
            self::createTable();
            Capsule::table(self::TABLE)->updateOrInsert(['id' => "billing-$serviceId"], ['service_id' => $serviceId, 'type' => 'billing', 'created_at' => time()]);
        } catch (\Throwable $e) {
            logModuleCall('deplo', 'Callback table', '', get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
    }

    private static function createTable(): void
    {
        if (Capsule::schema()->hasTable(self::TABLE)) {
            return;
        }
        Capsule::schema()->create(self::TABLE, function ($table) {
            $table->string('id', 191)->primary();
            $table->integer('service_id');
            $table->string('type', 64);
            $table->integer('created_at');
        });
    }

    /** @return int[] the servers in WHMCS whose callback secret signed this body */
    private static function signedBy(string $body, string $signature, int $now): array
    {
        if (!preg_match('~^t=(\d{1,12}),v1=([0-9a-f]{64})$~', $signature, $found) || abs($now - (int) $found[1]) > self::TOLERANCE) {
            return [];
        }
        $servers = [];
        foreach (Capsule::table('tblservers')->where('type', 'deplo')->get() as $server) {
            $secret = trim((string) $server->accesshash);
            if ($secret !== '' && hash_equals(hash_hmac('sha256', "$found[1].$body", $secret), $found[2])) {
                $servers[] = (int) $server->id;
            }
        }
        return $servers;
    }

    private static function once(array $event, array $servers): string
    {
        $id = (int) $event['service']['order_id'];
        $found = Service::whmcs('GetClientsProducts', ['serviceid' => $id])['products']['product'][0] ?? null;
        // A number WHMCS does not know can bring back the whole list.
        if (!$found || (int) $found['id'] !== $id || !in_array((int) $found['serverid'], $servers, true)) {
            return 'No such service here';
        }
        return Capsule::connection()->transaction(function () use ($event, $id, $found) {
            $at = (int) strtotime($event['created_at']);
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
        switch ($event['type']) {
            case 'service.ready':
                if (!self::overruled('service.address_changed', $id, (int) strtotime($event['created_at']))) {
                    Service::save($id, $service);
                }
                if ($found['status'] === 'Pending') {
                    Service::whmcs('UpdateClientProduct', ['serviceid' => $id, 'status' => 'Active']);
                }
                if ($url = Service::url($event['activation_url'] ?? null)) {
                    $language = Service::whmcs('GetClientsDetails', ['clientid' => $client])['client']['language'] ?? null;
                    Service::emailActivationLink($id, $url, $language);
                }
                break;
            case 'service.address_changed':
                Service::save($id, $service);
                logActivity("Deplo: service $id has a new address. IP: " . Service::ips($service), $client);
                break;
            case 'service.state_changed':
                if ($status = self::STATUSES[$service['state']] ?? null) {
                    Service::whmcs('UpdateClientProduct', ['serviceid' => $id, 'status' => $status]);
                }
                break;
            case 'service.deleted':
                Service::whmcs('UpdateClientProduct', ['serviceid' => $id, 'status' => 'Terminated']);
                break;
            case 'service.failed':
                logActivity("Deplo: service $id could not be created. " . ($service['error']['message'] ?? ''), $client);
                break;
            case 'service.usage_warning':
                $warning = $event['warning'];
                $percent = (int) floor($warning['used_mb'] * 100 / max(1, $warning['sold_mb']));
                logActivity("Deplo: service $id uses $percent% of its " . ($warning['resource'] === 'backup' ? 'backup space' : 'disk'), $client);
                break;
        }
    }
}
