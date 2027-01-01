<?php
// The callback address to give to Deplo: https://<whmcs>/modules/servers/deplo/callback.php

// WHMCS can answer before us, during an update or to a banned address, or print something. Deplo takes any 200 as
// "saved": when we do not get to our own answer, it has to try again.
$deploAnswered = false;
ob_start();
register_shutdown_function(function () use (&$deploAnswered): void {
    $deploAnswered || headers_sent() || http_response_code(503);
});

require_once __DIR__ . '/../../../init.php';
foreach (['DeploError', 'Client', 'Texts', 'Service', 'Callback'] as $class) {
    require_once __DIR__ . "/lib/$class.php";
}

[$status, $message] = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? Deplo\Whmcs\Callback::receive((string) file_get_contents('php://input'), $_SERVER['HTTP_X_DEPLO_SIGNATURE'] ?? '', time())
    : [405, 'Only Deplo calls this address'];
$deploAnswered = true;
ob_get_level() && ob_clean();
http_response_code($status);
header('Content-Type: text/plain; charset=utf-8');
echo $message;
