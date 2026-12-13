<?php

// Example Store in plain PHP: php -S 127.0.0.1:8434 index.php  (SWC_PREFIX=/api-docs for another prefix)
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php'; // in your app: vendor/autoload.php

use SwastikCodes\Docs;
use SwastikCodes\Docs\Attribute\Doc;

final class Product
{
    public function __construct(public int $id, public string $name, public float $price)
    {
    }
}

function listProducts(): array
{
    return [new Product(1, 'Mug', 4.5)];
}

function getProduct(int $id): Product
{
    return new Product($id, 'Mug', 4.5);
}

#[Doc(body: ['name' => 'Mug', 'price' => 4.5], responses: [201 => Product::class])]
function createProduct(): void
{
}

#[Doc(hidden: true)]
function internalStats(): array
{
    return [];
}

$routes = [
    ['GET', '/products', 'listProducts'],
    ['GET', '/products/{id}', 'getProduct'],
    ['POST', '/products', 'createProduct'],
    ['GET', '/internal', 'internalStats'],
    ['GET', '/health', static fn () => 'ok'],
];

if (Docs::serve(['routes' => $routes, 'prefix' => getenv('SWC_PREFIX') ?: '/swc', 'base_path' => __DIR__])) {
    return;
}

// The app's own (tiny) router.
$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($method === 'GET' && $path === '/health') {
    echo json_encode('ok');
} elseif ($method === 'GET' && $path === '/products') {
    echo json_encode(listProducts());
} elseif ($method === 'GET' && preg_match('~^/products/(\d+)$~', $path, $m)) {
    echo json_encode(getProduct((int) $m[1]));
} else {
    http_response_code(404);
    echo json_encode(['error' => 'Not found']);
}
