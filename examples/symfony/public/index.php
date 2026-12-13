<?php

// Example Store on Symfony: php -S 127.0.0.1:8433 -t public public/index.php  (SWC_PREFIX=/api-docs for another prefix)
use App\Kernel;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__) . '/vendor/autoload.php';

$kernel = new Kernel($_SERVER['APP_ENV'] ?? 'dev', true);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
