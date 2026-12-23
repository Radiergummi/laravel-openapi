<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Radiergummi\OpenApi\Support\Routing\CachedRouteClosure;
use Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes\UnserializeProbe;
use Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes\WakeupProbe;
use Radiergummi\OpenApi\Tests\Support\CachedRoutes;

uses()->group('routing', 'openapi');

it('returns nothing for a live closure', function (): void {
    $route = new Route(['GET'], 'flights', static fn() => null);

    expect(CachedRouteClosure::restore($route))->toBeNull();
});

it('returns nothing for a controller route', function (): void {
    $route = new Route(['GET'], 'flights', [
        'uses' => 'App\\Http\\Controllers\\FlightController@index',
        'controller' => 'App\\Http\\Controllers\\FlightController@index',
    ]);

    expect(CachedRouteClosure::restore($route))->toBeNull();
});

it('returns nothing for a payload that cannot be restored', function (string $payload): void {
    $route = new Route(['GET'], 'flights', ['uses' => $payload]);

    expect(CachedRouteClosure::restore($route))->toBeNull();
})->with([
    'truncated' => ['O:55:"Laravel\\SerializableClosure\\UnsignedSerializableClosure":1:{s:12:"seri'],
    'no serializer inside' => [
        'O:55:"Laravel\\SerializableClosure\\UnsignedSerializableClosure":1:{s:12:"serializable";N;}',
    ],
    'signed without a key' => [
        'O:47:"Laravel\\SerializableClosure\\SerializableClosure":1:{s:12:"serializable";N;}',
    ],
]);

it('restores a cached closure with the scope class it was declared in', function (): void {
    RouteFacade::get('/scoped', new WakeupProbe()->handler());
    CachedRoutes::cache();

    $closure = CachedRouteClosure::restore(CachedRoutes::route('scoped'));
    assert($closure instanceof Closure);

    expect(new ReflectionFunction($closure)->getClosureScopeClass()?->getName())
        ->toBe(WakeupProbe::class);
});

it('restores a closure bound to an application object without reviving that object', function (
    WakeupProbe|UnserializeProbe $probe,
): void {
    $probe::$restorations = 0;

    RouteFacade::get('/bound', $probe->handler());
    CachedRoutes::cache();

    $closure = CachedRouteClosure::restore(CachedRoutes::route('bound'));
    assert($closure instanceof Closure);

    expect($probe::$restorations)->toBe(0)
        ->and(new ReflectionFunction($closure)->getClosureThis())
        ->toBeInstanceOf(__PHP_Incomplete_Class::class);
})->with([
    '__wakeup' => [fn() => new WakeupProbe()],
    '__unserialize' => [fn() => new UnserializeProbe()],
]);
