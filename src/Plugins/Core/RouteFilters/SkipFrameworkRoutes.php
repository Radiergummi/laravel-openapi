<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\Core\RouteFilters;

use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Routing\Route;
use Override;
use Radiergummi\OpenApi\Contracts\Routing\RouteFilter;
use Radiergummi\OpenApi\Support\Routing\CachedRouteClosure;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;

use function dirname;
use function str_starts_with;

use const DIRECTORY_SEPARATOR;

/**
 * Excludes the routes Laravel registers on its own from the generated spec: the `/up` health
 * check and the local disk's file-serving routes.
 *
 * A route counts as the framework's when its handler's source is part of the framework. An
 * application route that points at a framework controller (`Route::view()`, `Route::redirect()`)
 * is the application's and stays in. Remove from `config('openapi.filters')` to document the
 * framework routes as well.
 *
 * A closure loaded from the route cache has no source file. It counts as the framework's when
 * the class that declares it is the file-serving provider. A health check registered as a
 * closure (Laravel 12) cannot be told from an application's closure there and stays in.
 */
#[Scoped]
final readonly class SkipFrameworkRoutes implements RouteFilter
{
    private const string HEALTH_CHECK_CONTROLLER = 'Illuminate\\Foundation\\Http\\HealthCheck';

    private string $frameworkDirectory;

    public function __construct()
    {
        // The `Illuminate` source root, two levels above the routing component's Route class.
        $this->frameworkDirectory = dirname(
            (string) new ReflectionClass(Route::class)->getFileName(),
            levels: 2,
        ) . DIRECTORY_SEPARATOR;
    }

    #[Override]
    public function shouldSkip(Route $route): bool
    {
        $handler = $route->getAction('uses');

        if ($handler instanceof Closure) {
            return $this->isWrittenInFramework($handler);
        }

        $cachedHandler = CachedRouteClosure::restore($route);

        if ($cachedHandler instanceof Closure) {
            return $this->isDeclaredByFramework($cachedHandler);
        }

        return $route->getControllerClass() === self::HEALTH_CHECK_CONTROLLER;
    }

    /**
     * @param Closure(mixed ...): mixed $handler
     */
    private function isWrittenInFramework(Closure $handler): bool
    {
        try {
            $sourceFile = new ReflectionFunction($handler)->getFileName();
        } catch (ReflectionException) {
            return false;
        }

        // Where the closure is written, not its scope class: a closure in an application route
        // file inherits the framework's route-file registrar as its scope.
        return $sourceFile !== false && str_starts_with($sourceFile, $this->frameworkDirectory);
    }

    /**
     * Identifies a framework closure restored from the route cache, which has no source file.
     *
     * Only the file-serving provider qualifies: it includes no file, so nothing but its own
     * closures carries its scope. The application builder, which declares the health closure
     * of older framework versions, also includes `routes/channels.php`, and nothing tells that
     * closure from an application's, so it stays documented.
     *
     * @param Closure(mixed ...): mixed $handler
     */
    private function isDeclaredByFramework(Closure $handler): bool
    {
        try {
            $scopeClass = new ReflectionFunction($handler)->getClosureScopeClass();
        } catch (ReflectionException) {
            return false;
        }

        return $scopeClass?->getName() === FilesystemServiceProvider::class;
    }
}
