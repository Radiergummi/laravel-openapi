<?php

declare(strict_types=1);

use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Configuration\ApplicationBuilder;
use Illuminate\Foundation\Http\HealthCheck;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteFileRegistrar;
use Illuminate\Routing\ViewController;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\ServiceProvider;
use Radiergummi\OpenApi\Plugins\Core\RouteFilters\SkipFrameworkRoutes;
use Radiergummi\OpenApi\Support\Routing\CachedRouteClosure;
use Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes\ApplicationFilesystemServiceProvider;
use Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes\UnserializeProbe;
use Radiergummi\OpenApi\Tests\Fixtures\CachedRoutes\WakeupProbe;
use Radiergummi\OpenApi\Tests\Support\CachedRoutes;

uses()->group('routing', 'openapi');

afterEach(fn() => CachedRoutes::removeRouteFiles());

/**
 * A closure declared outside any class, so it carries no scope class.
 */
function closureWithoutScopeClass(): Closure
{
    return static fn() => null;
}

function cachedScopeClass(Route $route): ?string
{
    $closure = CachedRouteClosure::restore($route);
    assert($closure instanceof Closure);

    return new ReflectionFunction($closure)->getClosureScopeClass()?->getName();
}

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

// region Cached routes

it('skips the cached file-serving routes', function (string $method): void {
    CachedRoutes::registerStorageRoutes();
    CachedRoutes::cache();

    $route = CachedRoutes::route('storage/{path}', $method);

    expect($route->getAction('uses'))->toBeString()
        ->and(cachedScopeClass($route))->toBe(FilesystemServiceProvider::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeTrue();
})->with(['GET', 'PUT']);

it('keeps a cached closure an application declares in its own subclass of the provider', function (): void {
    config()->set('filesystems.disks.local.serve', true);

    new ApplicationFilesystemServiceProvider(app())->boot();
    CachedRoutes::cache();

    $inherited = CachedRoutes::route('storage/{path}');
    $declared = CachedRoutes::route('downloads');

    // The inherited closures belong to the framework class that declares them; the subclass's
    // own closure is the application's.
    expect(cachedScopeClass($inherited))->toBe(FilesystemServiceProvider::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($inherited))->toBeTrue()
        ->and(cachedScopeClass($declared))->toBe(ApplicationFilesystemServiceProvider::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($declared))->toBeFalse();
});

it('keeps the cached health check closure, which shares its scope with application closures', function (
    string $health,
): void {
    CachedRoutes::registerThroughApplicationBuilder(health: $health);
    CachedRoutes::cache();

    $route = CachedRoutes::route(trim($health, '/'));

    expect($route->getAction('uses'))->toBeString()
        ->and(cachedScopeClass($route))->toBe(ApplicationBuilder::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
})
    ->with(['/up', '/status/up'])
    ->skip(class_exists(HealthCheck::class), 'This Laravel version registers the health check as a controller.');

it('skips the cached health check controller', function (): void {
    CachedRoutes::registerThroughApplicationBuilder(health: '/status/up');
    CachedRoutes::cache();

    $route = CachedRoutes::route('status/up');

    expect($route->getControllerClass())->toBe(HealthCheck::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeTrue();
})->skip(!class_exists(HealthCheck::class), 'This Laravel version registers the health check as a closure.');

it('keeps a cached closure that replaces the health route from the channels file', function (): void {
    CachedRoutes::registerThroughApplicationBuilder(
        health: '/status/up',
        channels: CachedRoutes::routeFile("Route::get('/status/up', static fn() => null);"),
    );
    CachedRoutes::cache();

    $route = CachedRoutes::route('status/up');

    expect($route->getAction('uses'))->toBeString()
        ->and(cachedScopeClass($route))->toBe(ApplicationBuilder::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps a cached channels file closure at a path excluded from maintenance mode', function (): void {
    PreventRequestsDuringMaintenance::except('/channel-closure');

    CachedRoutes::registerThroughApplicationBuilder(
        health: '/up',
        channels: CachedRoutes::routeFile("Route::get('/channel-closure', static fn() => null);"),
    );
    CachedRoutes::cache();

    $route = CachedRoutes::route('channel-closure');

    expect(app(PreventRequestsDuringMaintenance::class)->getExcludedPaths())
        ->toContain('/channel-closure')
        ->and(cachedScopeClass($route))->toBe(ApplicationBuilder::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps a cached closure declared in the broadcasting channels file', function (): void {
    CachedRoutes::registerThroughApplicationBuilder(
        channels: CachedRoutes::routeFile("Route::get('/channel-closure', static fn() => null);"),
    );
    CachedRoutes::cache();

    $route = CachedRoutes::route('channel-closure');

    // The builder includes the file itself, so the closure shares the health closure's scope.
    expect(cachedScopeClass($route))->toBe(ApplicationBuilder::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps a cached closure declared in an application route file', function (): void {
    new RouteFileRegistrar(app('router'))->register(
        CachedRoutes::routeFile("Route::get('/route-file-closure', static fn() => null);"),
    );
    CachedRoutes::cache();

    $route = CachedRoutes::route('route-file-closure');

    expect(cachedScopeClass($route))->toBe(RouteFileRegistrar::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps a cached closure declared in a file a service provider loads', function (): void {
    $routeFile = CachedRoutes::routeFile("Route::get('/provider-closure', static fn() => null);");

    new class (app(), $routeFile) extends ServiceProvider {
        public function __construct($app, private readonly string $routeFile)
        {
            parent::__construct($app);
        }

        public function boot(): void
        {
            $this->loadRoutesFrom($this->routeFile);
        }
    }->boot();

    CachedRoutes::cache();

    $route = CachedRoutes::route('provider-closure');

    expect(cachedScopeClass($route))->toBe(ServiceProvider::class)
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps a cached closure without a scope class', function (): void {
    RouteFacade::get('/unscoped', closureWithoutScopeClass());
    CachedRoutes::cache();

    $route = CachedRoutes::route('unscoped');

    expect(cachedScopeClass($route))->toBeNull()
        ->and(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

it('keeps a cached closure bound to an application object without reviving it', function (
    WakeupProbe|UnserializeProbe $probe,
): void {
    $probe::$restorations = 0;

    RouteFacade::get('/bound', $probe->handler());
    CachedRoutes::cache();

    $route = CachedRoutes::route('bound');

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse()
        ->and($probe::$restorations)->toBe(0)
        ->and(cachedScopeClass($route))->toBe($probe::class);
})->with([
    '__wakeup' => [fn() => new WakeupProbe()],
    '__unserialize' => [fn() => new UnserializeProbe()],
]);

it('keeps cached application controller and view routes', function (): void {
    RouteFacade::get('/flights', [SkipFrameworkRoutes::class, 'shouldSkip']);
    RouteFacade::view('/welcome', 'welcome');
    CachedRoutes::cache();

    expect(new SkipFrameworkRoutes()->shouldSkip(CachedRoutes::route('flights')))->toBeFalse()
        ->and(new SkipFrameworkRoutes()->shouldSkip(CachedRoutes::route('welcome')))->toBeFalse();
});

it('keeps a cached closure route whose payload cannot be restored', function (): void {
    $route = new Route(['GET'], 'broken', [
        'uses' => 'O:55:"Laravel\\SerializableClosure\\UnsignedSerializableClosure":1:{s:12:"seri',
    ]);

    expect(new SkipFrameworkRoutes()->shouldSkip($route))->toBeFalse();
});

// endregion
