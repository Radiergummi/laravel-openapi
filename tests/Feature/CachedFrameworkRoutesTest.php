<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Support\Facades\Route;
use Radiergummi\OpenApi\Tests\Support\CachedRoutes;

uses()->group('routing', 'openapi');

afterEach(fn() => CachedRoutes::removeRouteFiles());

it('leaves the framework routes it can identify out of the document when routes are cached', function (): void {
    CachedRoutes::registerStorageRoutes();
    CachedRoutes::registerThroughApplicationBuilder(
        health: '/up',
        channels: CachedRoutes::routeFile("Route::get('/channel-closure', static fn() => []);"),
    );
    Route::get('/application-closure', static fn(): array => []);

    CachedRoutes::cache();

    $paths = generateSpec()['paths'];

    // Where the health check is a closure it shares its declaring class with the channels file
    // closure, so it stays documented rather than risk hiding an application route.
    expect($paths)
        ->toHaveKeys(['/application-closure', '/channel-closure'])
        ->not->toHaveKey('/storage/{path}')
        ->and(array_key_exists('/up', $paths))->toBe(!class_exists(HealthCheck::class));
});

it('documents the same routes without the cache', function (): void {
    CachedRoutes::registerStorageRoutes();
    CachedRoutes::registerThroughApplicationBuilder(
        health: '/up',
        channels: CachedRoutes::routeFile("Route::get('/channel-closure', static fn() => []);"),
    );
    Route::get('/application-closure', static fn(): array => []);

    expect(generateSpec()['paths'])
        ->toHaveKeys(['/application-closure', '/channel-closure'])
        ->not->toHaveKey('/up')
        ->not->toHaveKey('/storage/{path}');
});
