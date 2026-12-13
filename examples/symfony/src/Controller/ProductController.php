<?php

namespace App\Controller;

use App\Dto\Product;
use App\Dto\ProductInput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use SwastikCodes\Docs\Attribute\Doc;

class ProductController
{
    /** @return list<Product> */
    #[Route('/products', methods: ['GET'])]
    public function listProducts(): JsonResponse
    {
        return new JsonResponse([new Product(1, 'Mug', 4.5)]);
    }

    /** @return Product */
    #[Route('/products/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function getProduct(int $id): JsonResponse
    {
        return new JsonResponse(new Product($id, 'Mug', 4.5));
    }

    #[Route('/products', methods: ['POST'])]
    #[Doc(responses: [201 => Product::class, 422 => ['description' => 'Invalid product']])]
    public function createProduct(#[MapRequestPayload] ProductInput $input): JsonResponse
    {
        return new JsonResponse(new Product(2, $input->name, $input->price), 201);
    }

    #[Route('/internal', methods: ['GET'])]
    #[Doc(hidden: true)]
    public function internalStats(): JsonResponse
    {
        return new JsonResponse(['requests' => 0]);
    }

    #[Route('/health', methods: ['GET'])]
    public function health(): Response
    {
        return new Response('ok');
    }
}
