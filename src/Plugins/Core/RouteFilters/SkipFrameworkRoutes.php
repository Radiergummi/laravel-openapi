<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Plugins\Core\RouteFilters;

use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Routing\Route;
use Override;
use Radiergummi\OpenApi\Contracts\Routing\RouteFilter;
use ReflectionException;
use ReflectionFunction;

use function str_starts_with;

/**
 * Excludes the routes Laravel registers on its own from the generated spec: the `/up` health
 * check and the local disk's file-serving routes.
 *
 * A route counts as the framework's when its handler is declared inside the framework itself.
 * An application route that points at a framework controller (`Route::view()`,
 * `Route::redirect()`) is the application's and stays in. Remove from
 * `config('openapi.filters')` to document the framework routes as well.
 */
#[Scoped]
final readonly class SkipFrameworkRoutes implements RouteFilter
{
    private const string FRAMEWORK_NAMESPACE = 'Illuminate\\';

    private const string HEALTH_CHECK_CONTROLLER = 'Illuminate\\Foundation\\Http\\HealthCheck';

    #[Override]
    public function shouldSkip(Route $route): bool
    {
        $handler = $route->getAction('uses');

        if ($handler instanceof Closure) {
            try {
                $declaringClass = new ReflectionFunction($handler)->getClosureScopeClass();
            } catch (ReflectionException) {
                return false;
            }

            return $declaringClass !== null
                && str_starts_with($declaringClass->getName(), self::FRAMEWORK_NAMESPACE);
        }

        return $route->getControllerClass() === self::HEALTH_CHECK_CONTROLLER;
    }
}
