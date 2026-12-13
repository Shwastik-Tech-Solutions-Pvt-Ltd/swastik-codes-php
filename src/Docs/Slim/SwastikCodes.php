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
 * Routes added after mount() are listed too. Describe what the code cannot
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

    /** @return list<array<string, mixed>> */
    public static function routes(App $app): array
    {
        $out = [];
        /** @var RouteInterface $route */
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            $methods = array_map('strtoupper', $route->getMethods());
            $all = !array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $methods);
            foreach ($all ? ['GET'] : $methods as $m) {
                if ($m === 'HEAD' && in_array('GET', $methods, true) || $m === 'OPTIONS') {
                    continue;
                }
                $callable = $route->getCallable();
                $out[] = ['method' => $m, 'path' => $route->getPattern(), 'handler' => $callable];
            }
        }

        return $out;
    }
}
