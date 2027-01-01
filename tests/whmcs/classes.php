<?php

namespace WHMCS\Database {
    class Capsule extends \Illuminate\Database\Capsule\Manager // E9
    {
    }
}

namespace WHMCS\Service {
    /** M21: a row with its columns; its password stays encrypted. */
    class Service extends \Illuminate\Database\Eloquent\Model
    {
        protected $table = 'tblhosting';
    }

    class Addon extends \Illuminate\Database\Eloquent\Model
    {
        protected $table = 'tblhostingaddons';
    }
}

namespace WHMCS\Module {
    use WHMCS\Database\Capsule;

    /** https://classdocs.whmcs.com/8.13/WHMCS/Module/Queue.html */
    class Queue
    {
        public static function add($serviceType, $serviceId, $module, $moduleAction, $lastAttemptError): void
        {
            $row = self::open($serviceType, $serviceId, $module, $moduleAction);
            $now = ['last_attempt' => date('Y-m-d H:i:s'), 'last_attempt_error' => $lastAttemptError];
            if ($row->exists()) {
                $row->increment('num_retries', 1, $now);
            } else {
                Capsule::table('tblmodulequeue')->insert(['service_type' => $serviceType, 'service_id' => $serviceId, 'module_name' => $module, 'module_action' => $moduleAction] + $now);
            }
        }

        public static function resolve($serviceType, $serviceId, $module, $moduleAction): void
        {
            self::open($serviceType, $serviceId, $module, $moduleAction)->update(['completed' => 1]);
        }

        private static function open(string $type, int $id, string $module, string $action)
        {
            return Capsule::table('tblmodulequeue')->where(['service_type' => $type, 'service_id' => $id, 'module_name' => $module, 'module_action' => $action, 'completed' => 0]);
        }
    }
}
