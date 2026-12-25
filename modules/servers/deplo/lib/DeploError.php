<?php

namespace Deplo\Whmcs;

/** A request that did not work. The message is for the provider's staff and never holds the key. */
final class DeploError extends \RuntimeException
{
    /** @param string $reason the error code of the API, or empty when the module itself stopped */
    public function __construct(string $message, public readonly string $reason = '')
    {
        parent::__construct($message);
    }
}
