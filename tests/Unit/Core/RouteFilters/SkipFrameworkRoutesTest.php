<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteFileRegistrar;
use Illuminate\Routing\ViewController;
use Radiergummi\OpenApi\Plugins\Core\RouteFilters\SkipFrameworkRoutes;

uses()->group('routing', 'openapi');

it('skips a closure route written inside the framework', function (): void {
    // Any closure the framework itself declares stands in for its health and file-serving routes.
    $handler = app()->wrap(static fn() => null);
    $route = new Route(['GET'], 'storage/{path}', $handler);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeTrue();
});

it('keeps a closure route declared in an application route file', function (): void {
    $routeFile = tempnam(sys_get_temp_dir(), 'routes') . '.php';
    file_put_contents(
        $routeFile,
        "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n"
        . "Route::get('/route-file-closure', static fn() => null);\n",
    );

    try {
        new RouteFileRegistrar(app('router'))->register($routeFile);
    } finally {
        unlink($routeFile);
    }

    $route = collect(app('router')->getRoutes()->getRoutes())
        ->first(static fn(Route $route): bool => $route->uri() === 'route-file-closure');

    assert($route instanceof Route);

    $handler = $route->getAction('uses');
    assert($handler instanceof Closure);

    // Its scope class is the framework's registrar, which must not make it a framework route.
    expect(new ReflectionFunction($handler)->getClosureScopeClass()?->getName())
        ->toBe(RouteFileRegistrar::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('skips the health check controller', function (): void {
    $route = new Route(['GET'], 'up', ['uses' => HealthCheck::class, 'controller' => HealthCheck::class]);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeTrue();
})->skip(!class_exists(HealthCheck::class), 'This Laravel version registers the health check as a closure.');

it('keeps an application closure route', function (): void {
    $route = new Route(['GET'], 'flights', static fn() => null);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps an application controller route', function (): void {
    $route = new Route(['GET'], 'flights', [
        'uses' => 'App\\Http\\Controllers\\FlightController@index',
        'controller' => 'App\\Http\\Controllers\\FlightController@index',
    ]);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps an application route that points at a framework controller', function (): void {
    $route = new Route(['GET'], 'welcome', [
        'uses' => ViewController::class,
        'controller' => ViewController::class,
    ]);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});
