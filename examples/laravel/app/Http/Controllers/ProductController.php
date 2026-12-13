<?php

namespace App\Http\Controllers;

use App\Data\Product;
use App\Http\Requests\StoreProductRequest;
use Illuminate\Http\JsonResponse;
use SwastikCodes\Docs\Attribute\Doc;

class ProductController
{
    /** @return list<Product> */
    public function listProducts(): array
    {
        return [new Product(1, 'Mug', 4.5)];
    }

    public function getProduct(int $id): Product
    {
        return new Product($id, 'Mug', 4.5);
    }

    #[Doc(responses: [201 => Product::class, 422 => ['description' => 'Invalid product']])]
    public function createProduct(StoreProductRequest $request): JsonResponse
    {
        return new JsonResponse(new Product(2, $request->string('name'), (float) $request->input('price')), 201);
    }

    public function destroy(int $id): JsonResponse
    {
        return new JsonResponse(null, 204);
    }

    #[Doc(hidden: true)]
    public function internalStats(): array
    {
        return ['requests' => 0];
    }
}
