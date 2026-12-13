<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Slim;

use Slim\App;
use Slim\Interfaces\RouteInterface;
use SwastikCodes\Docs;
use SwastikCodes\Docs\Psr15\SwastikCodesMiddleware;

/**
 * Slim 4: the pages as middleware, with the document built from the app's routes.
 *
 *     $app = AppFactory::create();
 *     $app->get('/products/{id}', [ProductController::class, 'getProduct']);
 *     SwastikCodes::mount($app);              // /swc/docs, /swc/collection
 *
 * Routes added after mount() are listed too, with the sign-in middleware in front
 * of them (the app's, a group's or the route's). Describe what the code cannot
 * tell with #[Doc] on the handler, or the `operations` option.
 */
final class SwastikCodes
{
    /** @param array<string, mixed> $options the Docs options (prefix, spec, config, title, operations, ...) */
    public static function mount(App $app, array $options = []): SwastikCodesMiddleware
    {
        if (!isset($options['spec']) && !isset($options['routes'])) {
            $options['routes'] = static fn (): array => self::routes($app);
        }
        $mw = new SwastikCodesMiddleware(new Docs($options), $app->getResponseFactory(), null, $app->getBasePath());
        $app->add($mw);

        return $mw;
    }

    /**
     * The app's routes, each with the middleware in front of it (the app's, its
     * groups' and its own) for sign-in detection.
     *
     * @return list<array<string, mixed>>
     */
    public static function routes(App $app): array
    {
        $out = [];
        $appLevel = self::chain($app->getMiddlewareDispatcher());
        /** @var RouteInterface $route */
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $methods = array_map('strtoupper', $route->getMethods());
            $all = !array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $methods);
            $middleware = $appLevel;
            if (method_exists($route, 'getGroups')) {
                foreach ($route->getGroups() as $group) {
                    foreach (self::prop($group, 'middleware') ?? [] as $mw) {
                        $middleware[] = $mw;
                    }
                }
            }
            foreach (self::chain(self::prop($route, 'middlewareDispatcher')) as $mw) {
                $middleware[] = $mw;
            }
            foreach ($all ? ['GET'] : $methods as $m) {
                if ($m === 'HEAD' && in_array('GET', $methods, true) || $m === 'OPTIONS') {
                    continue;
                }
                $callable = $route->getCallable();
                $out[] = ['method' => $m, 'path' => $route->getPattern(), 'handler' => $callable, 'middleware' => $middleware];
            }
        }

        return $out;
    }

    /** The middleware a Slim MiddlewareDispatcher holds (objects, class names, callables), outermost first. @return list<mixed> */
    private static function chain(mixed $dispatcher): array
    {
        $out = [];
        $node = is_object($dispatcher) ? self::prop($dispatcher, 'tip') : null;
        for ($i = 0; is_object($node) && $i < 64; $i++) {
            $rc = new \ReflectionObject($node);
            if (!$rc->isAnonymous() || !$rc->hasProperty('next')) {
                break; // the kernel: the route runner or the route itself
            }
            $mw = self::prop($node, 'middleware');
            if ($mw !== null && !$mw instanceof SwastikCodesMiddleware) {
                $out[] = $mw;
            }
            $node = self::prop($node, 'next');
        }

        return $out;
    }

    private static function prop(object $o, string $name): mixed
    {
        try {
            for ($rc = new \ReflectionObject($o); $rc !== false; $rc = $rc->getParentClass()) {
                if ($rc->hasProperty($name)) {
                    $p = $rc->getProperty($name);

                    return $p->isInitialized($o) ? $p->getValue($o) : null;
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }
}
