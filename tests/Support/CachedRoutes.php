<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Support;

use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use RuntimeException;

use function app;
use function config;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

/**
 * Registers the framework's own routes and caches the route table inside the test process.
 *
 * Testbench's `defineCacheRoutes()` skips itself under the parallel runner and caches in a
 * separate process that does not see the test's routes, so the steps of `route:cache` are
 * repeated here instead.
 */
final class CachedRoutes
{
    /** @var list<string> */
    private static array $routeFiles = [];

    /**
     * Writes a route file that has to outlive the test body.
     *
     * A closure is serialised from its source file, so the file must still exist when the
     * routes are cached. `removeRouteFiles()` deletes it.
     */
    public static function routeFile(string $statements): string
    {
        $file = tempnam(sys_get_temp_dir(), 'routes') . '.php';

        file_put_contents(
            $file,
            "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n{$statements}\n",
        );

        self::$routeFiles[] = $file;

        return $file;
    }

    public static function removeRouteFiles(): void
    {
        foreach (self::$routeFiles as $file) {
            @unlink($file);
            @unlink(substr($file, 0, -4));
        }

        self::$routeFiles = [];
    }

    /**
     * Registers the local disk's file-serving routes through the provider that declares them.
     */
    public static function registerStorageRoutes(): void
    {
        config()->set('filesystems.disks.local.serve', true);

        new FilesystemServiceProvider(app())->boot();
    }

    /**
     * Registers routes the way `bootstrap/app.php` does, through `withRouting()`.
     *
     * The health route and the `routes/channels.php` include are the builder's own code, so the
     * closures carry the scope class and the maintenance exclusion they have in an application.
     */
    public static function registerThroughApplicationBuilder(
        ?string $health = null,
        ?string $channels = null,
    ): void {
        $builder = new ApplicationBuilder(app());

        try {
            $builder->withRouting(health: $health);

            // The builder defers this to the `booting` hook, which has already run here.
            app()->register(RouteServiceProvider::class, force: true);
        } finally {
            RouteServiceProvider::loadRoutesUsing(null);
        }

        // `withRouting(channels:)` calls this itself, but on a booted application the include
        // would run before the routes above instead of after them.
        if ($channels !== null) {
            $builder->withBroadcasting($channels);
        }
    }

    /**
     * Replaces the router's routes with their cached form, as `route:cache` and the next boot do.
     */
    public static function cache(): void
    {
        $router = app('router');
        assert($router instanceof Router);

        $routes = $router->getRoutes();
        assert($routes instanceof RouteCollection);

        $routes->refreshNameLookups();
        $routes->refreshActionLookups();

        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }

        $cacheFile = tempnam(sys_get_temp_dir(), 'route-cache');

        file_put_contents($cacheFile, '<?php return ' . var_export($routes->compile(), true) . ';');

        try {
            $router->setCompiledRoutes(require $cacheFile);
        } finally {
            unlink($cacheFile);
        }
    }

    /**
     * Finds a registered route by method and URI.
     *
     * @throws RuntimeException
     */
    public static function route(string $uri, string $method = 'GET'): Route
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                return $route;
            }
        }

        throw new RuntimeException("No {$method} route registered at [{$uri}].");
    }
}
