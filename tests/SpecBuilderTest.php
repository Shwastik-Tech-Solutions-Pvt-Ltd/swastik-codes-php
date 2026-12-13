<?php

declare(strict_types=1);

namespace SwastikCodes\Tests;

use PHPUnit\Framework\TestCase;
use SwastikCodes\Docs;
use SwastikCodes\Docs\Attribute\Doc;
use SwastikCodes\Docs\Json;
use SwastikCodes\Docs\Rules;
use SwastikCodes\Docs\SpecBuilder;
use SwastikCodes\Tests\Fixtures\Product;
use SwastikCodes\Tests\Fixtures\ProductInput;

require_once __DIR__ . '/Fixtures/Product.php';

final class ProductController
{
    /** @return Product[] */
    public function index(): array
    {
        return [];
    }

    public function show(int $id): Product
    {
        return new Product($id, 'Mug', 4.5);
    }

    #[Doc(body: ProductInput::class, responses: [201 => Product::class, 422 => ['description' => 'Invalid']])]
    public function store(): void
    {
    }

    #[Doc(hidden: true)]
    public function internalStats(): void
    {
    }
}

final class SpecBuilderTest extends TestCase
{
    public function testOpenApiPath(): void
    {
        $cases = [
            '/users/:id' => '/users/{id}',
            '/users/{id}' => '/users/{id}',
            'users/{id?}' => '/users/{id}',
            '/users/{id:[0-9]+}' => '/users/{id}',
            '/users/{id:\d{3}}' => '/users/{id}',
            '/users/{id<\d+>}' => '/users/{id}',
            '/users/{page<\d+>?1}' => '/users/{page}',
            '/news[/{year}]' => '/news/{year}',
            '/files/*' => '/files/{path}',
            '/a//b/' => '/a/b',
            '/' => '/',
            '' => '/',
        ];
        foreach ($cases as $in => $want) {
            self::assertSame($want, SpecBuilder::openApiPath($in), $in);
        }
    }

    public function testSummariesAndTags(): void
    {
        self::assertSame('List products', SpecBuilder::defaultSummary('/products', 'listProducts'));
        self::assertSame('Products by id', SpecBuilder::defaultSummary('/products/{id}', ''));
        self::assertSame('Root', SpecBuilder::defaultSummary('/', null));
        self::assertSame('Find all', SpecBuilder::defaultSummary('/cats', 'CatsControllerFindAll'));
        self::assertSame('Orders', SpecBuilder::defaultTag('/api/v1/orders/{id}'));
        self::assertSame('list products', SpecBuilder::actionName('index', '/products'));
        self::assertSame('get category', SpecBuilder::actionName('show', '/categories/{category}'));
        self::assertSame('delete address', SpecBuilder::actionName('destroy', '/addresses/{id}'));
        self::assertSame('internalStats', SpecBuilder::actionName('internalStats', '/internal'));
    }

    public function testBuildFromRoutes(): void
    {
        $docs = new Docs([
            'config' => false,
            'base_path' => __DIR__ . '/data',
            'title' => 'Example Store API',
            'routes' => [
                ['GET', '/products', [ProductController::class, 'index']],
                ['GET', '/products/{id}', [ProductController::class, 'show']],
                ['POST', '/products', ProductController::class . '::store'],
                ['GET', '/internal', ProductController::class . '@internalStats'],
                ['GET', '/health', static fn () => 'ok'],
                ['GET', '/swc/docs', static fn () => 'ours'],
            ],
            'operations' => ['GET /health' => ['summary' => 'Health check', 'auth' => 'none']],
        ]);
        $d = $docs->document();
        self::assertSame('Example Store API', $d['info']['title']);
        self::assertSame(['/products', '/products/{id}', '/health'], array_keys($d['paths']));
        self::assertSame('List products', $d['paths']['/products']['get']['summary']);
        self::assertSame(['Products'], $d['paths']['/products']['get']['tags']);
        self::assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Product']], $d['paths']['/products']['get']['responses']['200']['content']['application/json']['schema']);
        self::assertSame('Get product', $d['paths']['/products/{id}']['get']['summary']);
        self::assertSame([['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]], $d['paths']['/products/{id}']['get']['parameters']);
        $post = $d['paths']['/products']['post'];
        self::assertSame('Create product', $post['summary']);
        self::assertSame(['$ref' => '#/components/schemas/ProductInput'], $post['requestBody']['content']['application/json']['schema']);
        self::assertSame(['201', '422'], array_map('strval', array_keys($post['responses'])));
        self::assertSame('Invalid', $post['responses']['422']['description']);
        self::assertSame([], $d['paths']['/health']['get']['security']);
        self::assertSame('Health check', $d['paths']['/health']['get']['summary']);
        $product = $d['components']['schemas']['Product'];
        self::assertSame(['id', 'name', 'price'], $product['required']);
        self::assertSame(['type' => 'string', 'enum' => ['draft', 'live'], 'default' => 'draft'], $product['properties']['status']);
        self::assertSame(['type' => 'array', 'items' => ['type' => 'string'], 'default' => []], $product['properties']['labels']);
        self::assertSame('The name shown in the shop.', $product['properties']['name']['description']);
        self::assertSame(['type' => 'string', 'format' => 'date-time'], $product['properties']['createdAt']);
        $input = $d['components']['schemas']['ProductInput'];
        self::assertSame(['name'], $input['required']);
        self::assertSame(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Product']], $input['properties']['related']);
    }

    public function testMatchesNpmBuilderOnPlainRoutes(): void
    {
        $doc = SpecBuilder::build([
            ['method' => 'GET', 'path' => '/users/:id', 'name' => 'getUser', 'meta' => ['query' => ['page' => 1, 'q' => ['type' => 'string', 'required' => true]]]],
            ['method' => 'POST', 'path' => '/users', 'meta' => ['body' => ['name' => 'John Doe', 'age' => 30], 'responses' => [201 => ['id' => 1]], 'auth' => 'bearer']],
            ['method' => 'DELETE', 'path' => '/users/:id', 'auth' => 'apiKey:header:X-Api-Key'],
        ], ['title' => 'T', 'base_path' => __DIR__ . '/data']);
        // npm buildSpec's output for the same routes (node -e "require('@swastik-codes/docs').buildSpec(...)").
        $want = '{"openapi":"3.0.3","info":{"title":"T","version":"1.0.0"},"paths":{"/users/{id}":{"get":{"summary":"Get user","tags":["Users"],"parameters":[{"name":"id","in":"path","required":true,"schema":{"type":"string"}},{"name":"page","in":"query","required":false,"schema":{"type":"integer"},"example":1},{"name":"q","in":"query","required":true,"schema":{"type":"string"}}],"responses":{"200":{"description":"Successful response"}}},"delete":{"summary":"Users by id","tags":["Users"],"parameters":[{"name":"id","in":"path","required":true,"schema":{"type":"string"}}],"responses":{"200":{"description":"Successful response"}},"security":[{"apiKey_X_Api_Key":[]}]}},"/users":{"post":{"summary":"Users","tags":["Users"],"requestBody":{"required":true,"content":{"application/json":{"schema":{"type":"object","properties":{"name":{"type":"string"},"age":{"type":"integer"}}},"example":{"name":"John Doe","age":30}}}},"responses":{"201":{"description":"Response","content":{"application/json":{"schema":{"type":"object","properties":{"id":{"type":"integer"}}},"example":{"id":1}}}}},"security":[{"bearerAuth":[]}]}}},"tags":[{"name":"Users"}],"components":{"securitySchemes":{"bearerAuth":{"type":"http","scheme":"bearer"},"apiKey_X_Api_Key":{"type":"apiKey","in":"header","name":"X-Api-Key"}}}}';
        self::assertSame($want, Json::encode($doc));
    }

    public function testLaravelRules(): void
    {
        $r = Rules::toSchema([
            'name' => 'required|string|max:255',
            'price' => ['required', 'numeric', 'min:0'],
            'status' => 'in:draft,live',
            'photo' => 'nullable|image|max:2048',
            'tags' => 'array',
            'tags.*' => 'string',
            'items.*.sku' => 'required|string',
            'address.city' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);
        self::assertTrue($r['multipart']);
        self::assertSame('{"type":"object","properties":{"name":{"type":"string","maxLength":255},"price":{"type":"number","minimum":0},"status":{"enum":["draft","live"],"type":"string"},"photo":{"type":"string","format":"binary"},"tags":{"type":"array","items":{"type":"string"}},"password":{"type":"string","minLength":8},"password_confirmation":{"type":"string","minLength":8},"address":{"type":"object","properties":{"city":{"type":"string"}},"required":["city"]},"items":{"type":"array","items":{"type":"object","properties":{"sku":{"type":"string"}},"required":["sku"]}}},"required":["name","price","password","password_confirmation","address","items"]}', Json::encode($r['schema']));
    }

    public function testEmptyRoutesHint(): void
    {
        $doc = SpecBuilder::build([], ['title' => 'X', 'base_path' => __DIR__ . '/data']);
        self::assertStringContainsString('No routes were found yet', $doc->info->description);
        self::assertSame('{}', Json::encode($doc->paths));
    }
}
