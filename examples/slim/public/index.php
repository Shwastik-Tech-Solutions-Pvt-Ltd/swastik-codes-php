<?php

// Example Store on Slim 4: php -S 127.0.0.1:8431 public/index.php  (SWC_PREFIX=/api-docs for another prefix)
declare(strict_types=1);

use Example\Store\ProductController;
use Slim\Factory\AppFactory;
use SwastikCodes\Docs\Slim\SwastikCodes;

require __DIR__ . '/../vendor/autoload.php';

$app = AppFactory::create();
SwastikCodes::mount($app, [
    'prefix' => getenv('SWC_PREFIX') ?: '/swc',
    'title' => 'Example Store API',
    'base_path' => dirname(__DIR__),
]);

$app->get('/products', [ProductController::class, 'listProducts']);
$app->get('/products/{id:\d+}', [ProductController::class, 'getProduct']);
$app->post('/products', [ProductController::class, 'createProduct']);
$app->get('/internal', [ProductController::class, 'internalStats']);
$app->get('/health', function ($request, $response) {
    $response->getBody()->write('ok');

    return $response;
});

$app->run();
