<?php
// The callback address to give to Deplo: https://<whmcs>/modules/servers/deplo/callback.php

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/lib/DeploError.php';
require_once __DIR__ . '/lib/Client.php';
require_once __DIR__ . '/lib/Service.php';
require_once __DIR__ . '/lib/Callback.php';

[$status, $message] = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? Deplo\Whmcs\Callback::receive((string) file_get_contents('php://input'), $_SERVER['HTTP_X_DEPLO_SIGNATURE'] ?? '', time())
    : [405, 'Only Deplo calls this address'];
http_response_code($status);
header('Content-Type: text/plain; charset=utf-8');
echo $message;
