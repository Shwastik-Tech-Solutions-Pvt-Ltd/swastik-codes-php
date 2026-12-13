<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Laravel;

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use SwastikCodes\Docs;

/**
 * Laravel: discovered automatically. Install the package and open /swc/docs.
 * `php artisan vendor:publish --tag=swastik-codes-config` writes config/swastik-codes.php.
 */
final class SwastikCodesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 3) . '/config/swastik-codes.php', 'swastik-codes');
        $this->app->singleton(Docs::class, function ($app): Docs {
            $cfg = (array) $app['config']->get('swastik-codes', []);
            $options = array_filter($cfg, static fn ($v) => $v !== null && $v !== '');
            unset($options['enabled']);
            $options['base_path'] ??= $app->basePath();
            if (!isset($options['config']) && ($cfg['config'] ?? null) === false) {
                $options['config'] = false;
            }
            $options['title'] ??= (string) $app['config']->get('app.name', 'API');
            if (!isset($options['spec']) && !isset($options['spec_file']) && empty($options['scan'])) {
                $l5 = self::l5SwaggerFile($app);
                if ($l5 !== null) {
                    $options['spec_file'] = $l5;
                } else {
                    $flags = Docs::flags($options);
                    $options['routes'] = static fn (): array => RouteReader::routes($app['router'], $app, $flags);
                    $options['hint'] = 'No routes were found yet. Add routes to routes/web.php or routes/api.php, or set `spec_file` in config/swastik-codes.php.';
                }
            }

            return new Docs($options);
        });
    }

    public function boot(): void
    {
        $this->publishes([dirname(__DIR__, 3) . '/config/swastik-codes.php' => $this->app->configPath('swastik-codes.php')], 'swastik-codes-config');
        Docs::$logger ??= static function (string $m): void {
            try {
                Log::warning($m);
            } catch (\Throwable) {
                error_log($m);
            }
        };
        if (!$this->app['config']->get('swastik-codes.enabled', true)) {
            return;
        }
        if ($this->app->runningInConsole() && !$this->app->runningUnitTests()) {
            return;
        }
        $kernel = $this->app->make(HttpKernel::class);
        if (method_exists($kernel, 'prependMiddleware')) {
            // Global and first: the pages answer before sessions, CSRF and routing.
            $kernel->prependMiddleware(ServeDocs::class);
        }
    }

    /** The document darkaonline/l5-swagger generates, when there is one. */
    private static function l5SwaggerFile($app): ?string
    {
        $config = $app['config'];
        if (!$config->has('l5-swagger')) {
            return null;
        }
        $default = (string) $config->get('l5-swagger.default', 'default');
        $dir = $config->get("l5-swagger.documentations.{$default}.paths.docs") ?? $config->get('l5-swagger.defaults.paths.docs') ?? $app->storagePath() . '/api-docs';
        $name = $config->get("l5-swagger.documentations.{$default}.paths.docs_json") ?? 'api-docs.json';
        $file = rtrim((string) $dir, '/\\') . '/' . $name;

        return is_file($file) ? $file : null;
    }
}
