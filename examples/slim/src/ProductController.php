<?php

declare(strict_types=1);

namespace Example\Store;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use SwastikCodes\Docs\Attribute\Doc;

final class ProductController
{
    public function listProducts(Request $request, Response $response): Response
    {
        $response->getBody()->write(json_encode([new Product(1, 'Mug', 4.5)]));

        return $response->withHeader('Content-Type', 'application/json');
    }

    public function getProduct(Request $request, Response $response, array $args): Response
    {
        $response->getBody()->write(json_encode(new Product((int) $args['id'], 'Mug', 4.5)));

        return $response->withHeader('Content-Type', 'application/json');
    }

    #[Doc(body: ProductInput::class, responses: [201 => Product::class, 422 => ['description' => 'Invalid product']])]
    public function createProduct(Request $request, Response $response): Response
    {
        return $response->withStatus(201);
    }

    #[Doc(hidden: true)]
    public function internalStats(Request $request, Response $response): Response
    {
        return $response;
    }
}
