<?php

namespace WHMCS\Module;

/** https://classdocs.whmcs.com/8.13/WHMCS/Module/Queue.html */
class Queue
{
    public static function resolve($serviceType, $serviceId, $module, $moduleAction): void
    {
        \stub_record('queue', [$serviceType, $serviceId, $module, $moduleAction]);
    }
}
