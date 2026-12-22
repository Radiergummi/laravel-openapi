<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Routing\Route;
use Illuminate\Routing\ViewController;
use Radiergummi\OpenApi\Plugins\Core\RouteFilters\SkipFrameworkRoutes;

uses()->group('routing', 'openapi');

it('skips a closure route the framework declares', function (): void {
    // Scoped the way the local-disk serving routes are: a closure declared inside a framework class.
    $handler = Closure::bind(static fn() => null, null, FilesystemServiceProvider::class);
    $route = new Route(['GET'], 'storage/{path}', $handler);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeTrue();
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
