<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Radiergummi\OpenApi\Tests\Support\CachedRoutes;

uses()->group('routing', 'openapi');

afterEach(fn() => CachedRoutes::removeRouteFiles());

it('leaves the framework routes out of the document when routes are cached', function (): void {
    CachedRoutes::registerStorageRoutes();
    CachedRoutes::registerThroughApplicationBuilder(
        health: '/up',
        channels: CachedRoutes::routeFile("Route::get('/channel-closure', static fn() => []);"),
    );
    Route::get('/application-closure', static fn(): array => []);

    CachedRoutes::cache();

    expect(generateSpec()['paths'])
        ->toHaveKeys(['/application-closure', '/channel-closure'])
        ->not->toHaveKey('/up')
        ->not->toHaveKey('/storage/{path}');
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
