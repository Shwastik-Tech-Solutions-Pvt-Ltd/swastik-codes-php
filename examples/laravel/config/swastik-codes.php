<?php

// Published with: php artisan vendor:publish --tag=swastik-codes-config
return [
    'enabled' => env('SWASTIK_CODES_ENABLED', true),
    'prefix' => env('SWASTIK_CODES_PREFIX', '/swc'),
    'spec_file' => null,
    'scan' => null,
    'config' => null,
    'title' => 'Example Store API',
    'version' => '1.0.0',
    'description' => null,
    'auth' => null,
    'operations' => [],
    'csp' => true,
];
