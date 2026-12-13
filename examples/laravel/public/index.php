<?php

// Example Store on Laravel: php -S 127.0.0.1:8432 -t public public/index.php
// (SWASTIK_CODES_PREFIX=/api-docs for another prefix)
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

(require_once __DIR__.'/../bootstrap/app.php')->handleRequest(Request::capture());
