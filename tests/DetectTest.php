<?php

declare(strict_types=1);

namespace SwastikCodes\Tests;

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router as LaravelRouter;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteCollectorProxy;
use SwastikCodes\Docs;
use SwastikCodes\Docs\Json;
use SwastikCodes\Docs\Laravel\RouteReader as LaravelReader;
use SwastikCodes\Docs\Slim\SwastikCodes as SlimDocs;
use SwastikCodes\Docs\SpecBuilder;
use SwastikCodes\Docs\Symfony\RouteReader as SymfonyReader;
use SwastikCodes\Tests\Fixtures\Detect\AddRequestId;
use SwastikCodes\Tests\Fixtures\Detect\ApiKeyAuthenticator;
use SwastikCodes\Tests\Fixtures\Detect\CheckPartner;
use SwastikCodes\Tests\Fixtures\Detect\EnsureUserIsSubscribed;
use SwastikCodes\Tests\Fixtures\Detect\OnlyStaff;
use SwastikCodes\Tests\Fixtures\Detect\ProductController;
use SwastikCodes\Tests\Fixtures\Detect\Psr7ProductController;
use SwastikCodes\Tests\Fixtures\Detect\SymfonyProductController;
use SwastikCodes\Tests\Fixtures\Detect\TokenMiddleware;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallContext;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Container as SymfonyContainer;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router as SymfonyRouter;
use Symfony\Component\Security\Http\AccessMap;

require_once __DIR__ . '/Fixtures/Detect.php';

final class DetectTest extends TestCase
{
    /** @return array<string, mixed> the document as arrays */
    private static function doc(\stdClass $doc): array
    {
        return json_decode(Json::encode($doc), true);
    }

    private static function laravelRouter(): LaravelRouter
    {
        $container = new Container();
        $router = new LaravelRouter(new Dispatcher($container), $container);
        $router->aliasMiddleware('partner', CheckPartner::class);
        $router->middlewareGroup('admin', ['auth', 'throttle:60,1']);
        $router->get('/products', [ProductController::class, 'index']);
        $router->post('/products', [ProductController::class, 'store'])->middleware('auth:sanctum');
        $router->get('/products/{id}', [ProductController::class, 'show']);
        $router->put('/products/{id}', [ProductController::class, 'update'])->middleware('auth.basic');
        $router->delete('/products/{id}', [ProductController::class, 'destroy'])->middleware('admin');
        $router->post('/login', [ProductController::class, 'login'])->middleware('guest');
        $router->get('/partners/orders', static fn () => [])->middleware('partner');
        $router->get('/subscriptions', static fn () => [])->middleware(EnsureUserIsSubscribed::class);
        $router->get('/staff', static fn () => [])->middleware(OnlyStaff::class);
        $router->get('/ping', static fn () => [])->middleware(['throttle:60,1', AddRequestId::class]);
        $router->get('/orders/{id}', static fn () => [])->middleware('can:view,order');
        $router->group(['middleware' => 'auth:api'], static function (LaravelRouter $r): void {
            $r->get('/me', static fn () => []);
            $r->get('/catalogue', static fn () => [])->withoutMiddleware('auth:api');
        });

        return $router;
    }

    public function testLaravelSignIn(): void
    {
        $d = self::doc(SpecBuilder::build(LaravelReader::routes(self::laravelRouter()), ['base_path' => __DIR__]));
        $sec = static fn (string $m, string $p) => $d['paths'][$p][$m]['security'] ?? null;
        self::assertNull($sec('get', '/products'));
        self::assertSame([['bearerAuth' => []]], $sec('post', '/products'));         // auth:sanctum
        self::assertSame([['basicAuth' => []]], $sec('put', '/products/{id}'));      // auth.basic
        self::assertSame([['bearerAuth' => []]], $sec('delete', '/products/{id}'));  // group "admin" → auth
        self::assertNull($sec('post', '/login'));                                    // guest; bearerToken() on a sign-in route
        self::assertSame([['apiKey_X_Api_Key' => []]], $sec('get', '/partners/orders')); // alias → class reading X-Api-Key
        self::assertSame(['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Api-Key'], $d['components']['securitySchemes']['apiKey_X_Api_Key']);
        self::assertSame([['bearerAuth' => []]], $sec('get', '/subscriptions'));     // named like sign-in
        self::assertSame([['bearerAuth' => []]], $sec('get', '/staff'));             // abort(403)
        self::assertNull($sec('get', '/ping'));
        self::assertSame([['bearerAuth' => []]], $sec('get', '/orders/{id}'));       // can:
        self::assertSame([['bearerAuth' => []]], $sec('get', '/me'));                // group auth:api
        self::assertNull($sec('get', '/catalogue'));                                 // withoutMiddleware

        $off = self::doc(SpecBuilder::build(LaravelReader::routes(self::laravelRouter(), null, Docs::flags(['detect_auth' => false])), ['base_path' => __DIR__]));
        self::assertArrayNotHasKey('security', $off['paths']['/me']['get']);
        $extra = self::doc(SpecBuilder::build(LaravelReader::routes(self::laravelRouter(), null, Docs::flags(['detect_auth' => ['/^Add/']])), ['base_path' => __DIR__]));
        self::assertSame([['bearerAuth' => []]], $extra['paths']['/ping']['get']['security']);
        $global = self::doc(SpecBuilder::build(LaravelReader::routes(self::laravelRouter(), null, Docs::flags(['auth' => 'bearer'])), ['base_path' => __DIR__, 'auth' => 'bearer']));
        self::assertSame([['bearerAuth' => []]], $global['security']);
        self::assertArrayNotHasKey('security', $global['paths']['/partners/orders']['get']);
    }

    public function testLaravelRequestAndResponses(): void
    {
        $d = self::doc(SpecBuilder::build(LaravelReader::routes(self::laravelRouter()), ['base_path' => __DIR__]));
        // inline $request->validate([...])
        $store = $d['paths']['/products']['post'];
        $body = $store['requestBody']['content']['multipart/form-data']['schema'];
        self::assertSame(['name', 'price', 'status'], $body['required']);
        self::assertSame(['type' => 'string', 'maxLength' => 120], $body['properties']['name']);
        self::assertSame(['type' => 'number', 'minimum' => 0], $body['properties']['price']);
        self::assertSame(['pending', 'paid'], $body['properties']['status']['enum']);
        self::assertSame(['red', 'blue'], $body['properties']['colour']['enum']);
        self::assertSame(['type' => 'string', 'format' => 'binary'], $body['properties']['photo']);
        self::assertSame('array', $body['properties']['tags']['type']);
        self::assertSame(['201', '422'], array_map('strval', array_keys($store['responses'])));
        self::assertSame('Validation failed', $store['responses']['422']['description']);

        // fields read in the code
        $index = $d['paths']['/products']['get'];
        $params = [];
        foreach ($index['parameters'] as $p) {
            $params[$p['in'] . ':' . $p['name']] = $p;
        }
        self::assertSame(['type' => 'integer', 'default' => 1], $params['query:page']['schema']);
        self::assertSame(1, $params['query:page']['example']);
        self::assertSame('string', $params['query:q']['schema']['type']);
        self::assertArrayHasKey('header:X-Tenant-Id', $params);
        $update = $d['paths']['/products/{id}']['put'];
        $ub = $update['requestBody']['content']['multipart/form-data']['schema'];
        self::assertSame(['name'], $ub['required']);                                  // if (!$name) abort(400)
        self::assertSame('binary', $ub['properties']['avatar']['format']);
        self::assertSame(['204', '400'], array_map('strval', array_keys($update['responses'])));

        // Eloquent API resources
        $list = $index['responses']['200']['content']['application/json']['schema'];
        self::assertSame(['type' => 'object', 'properties' => ['data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ProductResource']]]], $list);
        $show = $d['paths']['/products/{id}']['get']['responses'];
        self::assertSame(['$ref' => '#/components/schemas/ProductResource'], $show['200']['content']['application/json']['schema']['properties']['data']);
        self::assertArrayHasKey('404', $show);                                        // findOrFail
        $res = $d['components']['schemas']['ProductResource']['properties'];
        self::assertSame(['type' => 'integer'], $res['id']);
        self::assertSame(['type' => 'string'], $res['name']);
        self::assertSame(['type' => 'number'], $res['price']);                        // $casts wins over @property
        self::assertSame(['type' => 'integer'], $res['stock']);
        self::assertSame(['type' => 'string', 'format' => 'date-time'], $res['released']);
        self::assertSame('object', $res['links']['type']);

        $off = self::doc(SpecBuilder::build(LaravelReader::routes(self::laravelRouter(), null, ['infer' => false]), ['base_path' => __DIR__]));
        self::assertSame(['type' => 'object'], $off['paths']['/products']['post']['requestBody']['content']['application/json']['schema']);
        self::assertArrayNotHasKey('parameters', $off['paths']['/products']['get']);
    }

    public function testEloquentModel(): void
    {
        $types = new Docs\TypeSchema();
        $s = self::doc(Docs\Laravel\Eloquent::modelSchema(Fixtures\Detect\Product::class, $types));
        self::assertSame(['id', 'name', 'price', 'sku', 'in_stock', 'status', 'released_at', 'created_at', 'updated_at'], array_keys($s['properties']));
        self::assertSame(['type' => 'boolean'], $s['properties']['in_stock']);
        self::assertSame(['type' => 'string', 'enum' => ['pending', 'paid']], $s['properties']['status']);                // enum cast
        self::assertSame(['type' => 'string', 'format' => 'date-time'], $s['properties']['released_at']);
    }

    private static function symfony(array $flags = []): array
    {
        $routes = new RouteCollection();
        $add = static function (string $name, string $path, string $method, string $action) use ($routes): void {
            $routes->add($name, new SymfonyRoute($path, ['_controller' => [SymfonyProductController::class, $action]], methods: [$method]));
        };
        $add('product_list', '/api/products', 'GET', 'list');
        $add('product_create', '/api/products', 'POST', 'create');
        $add('ping', '/api/ping', 'GET', 'ping');
        $add('api_orders', '/api/orders', 'GET', 'admin');
        $add('admin_stats', '/admin/stats', 'GET', 'admin');
        $add('orders', '/orders', 'GET', 'admin');
        $add('dev_create', '/dev/products', 'POST', 'create');
        $router = new SymfonyRouter(new ClosureLoader(), static fn () => $routes);

        $access = new AccessMap();
        $access->add(new PathRequestMatcher('^/admin'), ['ROLE_ADMIN']);
        $access->add(new PathRequestMatcher('^/api/orders'), ['IS_AUTHENTICATED_FULLY']);
        $access->add(new PathRequestMatcher('^/orders'), ['ROLE_USER']);
        $access->add(new PathRequestMatcher('^/'), ['PUBLIC_ACCESS']);

        $container = new SymfonyContainer();
        $firewalls = [
            'dev' => [new PathRequestMatcher('^/dev'), new FirewallConfig('dev', 'checker', null, false)],
            'admin' => [new PathRequestMatcher('^/admin'), new FirewallConfig('admin', 'checker', null, true, true, null, null, null, null, null, ['http_basic'])],
            'api' => [new PathRequestMatcher('^/api'), new FirewallConfig('api', 'checker', null, true, true, null, null, null, null, null, [ApiKeyAuthenticator::class])],
            'main' => [null, new FirewallConfig('main', 'checker', null, true, true, null, null, null, null, null, ['access_token'])],
        ];
        $map = [];
        foreach ($firewalls as $name => [$matcher, $config]) {
            $container->set('security.firewall.map.context.' . $name, new FirewallContext([], null, null, $config));
            $map['security.firewall.map.context.' . $name] = $matcher;
        }

        return self::doc(SpecBuilder::build(SymfonyReader::routes($router, $flags, $access, new FirewallMap($container, $map)), ['base_path' => __DIR__]));
    }

    public function testSymfonySignIn(): void
    {
        $d = self::symfony();
        $sec = static fn (string $m, string $p) => $d['paths'][$p][$m]['security'] ?? null;
        self::assertSame([], $sec('get', '/api/products'));                                 // PUBLIC_ACCESS in access_control
        self::assertSame([['apiKey_X_API_KEY' => []]], $sec('post', '/api/products'));    // #[IsGranted] + custom authenticator reading X-API-KEY
        self::assertSame([], $sec('get', '/api/ping'));                                   // #[IsGranted('PUBLIC_ACCESS')]
        self::assertSame([['apiKey_X_API_KEY' => []]], $sec('get', '/api/orders'));       // access_control
        self::assertSame([['basicAuth' => []]], $sec('get', '/admin/stats'));             // access_control + http_basic firewall
        self::assertSame([['bearerAuth' => []]], $sec('get', '/orders'));                 // access_token firewall
        self::assertNull($sec('post', '/dev/products'));                                  // security: false
        $off = self::symfony(['detect' => false]);
        self::assertArrayNotHasKey('security', $off['paths']['/orders']['get']);
    }

    public function testSymfonyRequest(): void
    {
        $d = self::symfony();
        $list = $d['paths']['/api/products']['get'];
        $names = array_map(static fn ($p) => $p['in'] . ':' . $p['name'], $list['parameters']);
        self::assertSame(['query:limit', 'header:X-Store-Id'], $names);
        self::assertSame(['type' => 'integer', 'default' => 20], $list['parameters'][0]['schema']);
        $create = $d['paths']['/api/products']['post'];
        $body = $create['requestBody']['content']['multipart/form-data']['schema'];
        self::assertSame(['name', 'image'], array_keys($body['properties']));
        self::assertSame(['201'], array_map('strval', array_keys($create['responses'])));
    }

    public function testSlimMiddlewareAndPsr7(): void
    {
        $app = AppFactory::create();
        $app->get('/products', [Psr7ProductController::class, 'search']);
        $app->post('/documents', [Psr7ProductController::class, 'upload'])->add(new TokenMiddleware());
        $app->group('/account', static function (RouteCollectorProxy $g): void {
            $g->get('/me', [Psr7ProductController::class, 'me']);
        })->add('SwastikCodes\Tests\Fixtures\Detect\requireAuth');
        $docs = new Docs(['routes' => static fn () => SlimDocs::routes($app), 'config' => false, 'base_path' => __DIR__]);
        $d = $docs->document();
        self::assertArrayNotHasKey('security', $d['paths']['/products']['get']);
        self::assertSame([['bearerAuth' => []]], $d['paths']['/documents']['post']['security']);   // reads Authorization
        self::assertSame([['bearerAuth' => []]], $d['paths']['/account/me']['get']['security']);   // group middleware named requireAuth
        self::assertSame('sort', $d['paths']['/products']['get']['parameters'][0]['name']);
        self::assertSame('name', $d['paths']['/products']['get']['parameters'][0]['example']);
        $up = $d['paths']['/documents']['post'];
        self::assertSame(['title', 'document'], array_keys($up['requestBody']['content']['multipart/form-data']['schema']['properties']));
        self::assertSame(['201'], array_map('strval', array_keys($up['responses'])));
    }

    public function testPlainRoutes(): void
    {
        $routes = [
            ['GET', '/orders', 'SwastikCodes\Tests\Fixtures\Detect\listOrders'],
            ['method' => 'GET', 'path' => '/reports', 'name' => 'listReports', 'middleware' => ['SwastikCodes\Tests\Fixtures\Detect\requireAuth']],
            ['method' => 'GET', 'path' => '/staff', 'name' => 'listStaff', 'middleware' => 'mustBeStaff'],
        ];
        $d = (new Docs(['routes' => $routes, 'config' => false, 'base_path' => __DIR__]))->document();
        self::assertSame([['apiKey_X_Api_Key' => []]], $d['paths']['/orders']['get']['security']);    // $_SERVER['HTTP_X_API_KEY']
        self::assertSame('status', $d['paths']['/orders']['get']['parameters'][0]['name']);          // $_GET['status']
        self::assertSame([['bearerAuth' => []]], $d['paths']['/reports']['get']['security']);
        self::assertArrayNotHasKey('security', $d['paths']['/staff']['get']);
        $d = (new Docs(['routes' => $routes, 'config' => false, 'base_path' => __DIR__, 'detect_auth' => ['mustBeStaff']]))->document();
        self::assertSame([['bearerAuth' => []]], $d['paths']['/staff']['get']['security']);
        $d = (new Docs(['routes' => $routes, 'config' => false, 'base_path' => __DIR__, 'detect_auth' => false, 'infer_request' => false]))->document();
        self::assertArrayNotHasKey('security', $d['paths']['/orders']['get']);
        self::assertArrayNotHasKey('parameters', $d['paths']['/orders']['get']);
    }

    public function testInlineRuleParsing(): void
    {
        $src = <<<'PHP'
            $v = Validator::make($request->only(['a', 'b']), [
                'email' => ['required', 'email'],
                'role' => 'in:admin,staff',
                "age" => 'integer|between:18,99',
                'password' => ['required', Password::min(8)],
                'avatar' => [File::image()->max(1024)],
                'meta' => ['array', fn ($a, $v, $fail) => null],
            ]);
            PHP;
        $rules = Docs\Infer::inlineRules($src);
        self::assertSame(['required', 'email'], $rules['email']);
        self::assertSame(['in:admin,staff'], $rules['role']);
        self::assertSame(['integer', 'between:18,99'], $rules['age']);
        self::assertSame(['required', 'string', 'password', 'min:8'], $rules['password']);
        self::assertSame(['file'], $rules['avatar']);
        self::assertSame(['array'], $rules['meta']);
        self::assertSame([201, 404, 403], Docs\Infer::statuses('return response()->json($p, 201); abort_if(!$p, 404); $this->authorize("update", $p);'));
    }
}
