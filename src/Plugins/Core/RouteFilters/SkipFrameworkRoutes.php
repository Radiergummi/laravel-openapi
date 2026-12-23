<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\Core\RouteFilters;

use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Routing\Route;
use Override;
use Radiergummi\OpenApi\Contracts\Routing\RouteFilter;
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

        if (!$handler instanceof Closure) {
            return $route->getControllerClass() === self::HEALTH_CHECK_CONTROLLER;
        }

        try {
            $sourceFile = new ReflectionFunction($handler)->getFileName();
        } catch (ReflectionException) {
            return false;
        }

        // Where the closure is written, not its scope class: a closure in an application route
        // file inherits the framework's route-file registrar as its scope.
        return $sourceFile !== false && str_starts_with($sourceFile, $this->frameworkDirectory);
    }
}
