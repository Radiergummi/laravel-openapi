<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature\Lint;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route as RouteFacade;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Radiergummi\OpenApi\Attributes\Description;
use Radiergummi\OpenApi\Attributes\Summary;
use Radiergummi\OpenApi\Contracts\Lint\Rule;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Enums\HttpMethod;
use Radiergummi\OpenApi\Extensions\OpenApiExtensions;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\FindingLocation;
use Radiergummi\OpenApi\Lint\FindingOriginResolver;
use Radiergummi\OpenApi\Lint\RuleRegistry;
use Radiergummi\OpenApi\Lint\Visitors\OperationRule;
use Radiergummi\OpenApi\Support\Generator\OpenApiGenerationOrchestrator;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Tests\Fixtures\AddressFixtureData;
use ReflectionMethod;

use function array_keys;
use function array_map;
use function data_get;

uses()->group('openapi', 'lint');

class ResolverFixtureController extends Controller
{
    /**
     * @deprecated
     */
    #[Summary('List the things')]
    public function index(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }

    /**
     * @deprecated
     */
    #[Summary('Every derived member')]
    #[Description('An operation that has all of them.')]
    public function complete(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }

    public function nested(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }
}

beforeEach(function (): void {
    RouteFacade::get('/resolver/things', [ResolverFixtureController::class, 'index']);
    RouteFacade::get('/resolver/complete', [ResolverFixtureController::class, 'complete'])
        ->middleware('auth:sanctum');
    RouteFacade::get('/resolver/nested', [ResolverFixtureController::class, 'nested']);
    // No route exists at `/resolver/lone`: its `get` operation pointer, read as shorthand, is
    // this path item.
    RouteFacade::get('/resolver/lone/get', [ResolverFixtureController::class, 'nested']);
});

afterEach(function (): void {
    OpenApiExtensions::flush();
});

function resolverMap(): SourceMap
{
    return app(OpenApiGenerationOrchestrator::class)->explainOne('default');
}

/**
 * @return ?array<string, mixed>
 */
function resolveOrigin(
    string $ruleId,
    ?string $uri = null,
    ?string $pointer = null,
    ?HttpMethod $method = HttpMethod::Get,
): ?array {
    $finding = new Finding(
        ruleId: $ruleId,
        severity: Severity::Improvable,
        message: 'message',
        location: new FindingLocation(
            routeMethod: $uri === null ? null : $method,
            routeUri: $uri,
            jsonPointer: $pointer,
        ),
    );

    return new FindingOriginResolver()->resolve($finding, resolverMap())?->toArray();
}

const THINGS_OPERATION = '/paths/~1resolver~1things/get';

// region The finding's own pointer

it('resolves the finding\'s own pointer, in the fragment form the lint tree writes', function (): void {
    $origin = resolveOrigin('any.rule', pointer: '#/paths/~1resolver~1things/get/summary');

    expect(data_get($origin, 'pointer'))->toBe(THINGS_OPERATION . '/summary')
        ->and(data_get($origin, 'stages'))->toBe([PathsStage::class])
        ->and(data_get($origin, 'operation.action'))->toBe(ResolverFixtureController::class . '::index')
        ->and(data_get($origin, 'field.source'))->toBe('#[Summary] (method)');
});

it('prefers the finding\'s own pointer over the member its rule is listed under', function (): void {
    $origin = resolveOrigin(
        'summary.missing',
        uri: '/resolver/things',
        pointer: '#/paths/~1resolver~1things/get/deprecated',
    );

    expect(data_get($origin, 'pointer'))->toBe(THINGS_OPERATION . '/deprecated')
        ->and(data_get($origin, 'field.field'))->toBe('deprecated');
});

it('treats a pointer that only resolves as shorthand as a miss', function (): void {
    // Unescaped, this reads as the tokens `paths`, `resolver`, `things`, `get`, `summary`, which
    // `openapi:explain` would resolve to the operation for a person typing it.
    expect(resolveOrigin('any.rule', pointer: '/paths/resolver/things/get/summary'))->toBeNull();
});

it('cites nothing for a pointer to a component the map has no record of', function (): void {
    expect(resolveOrigin('ref.broken', pointer: '#/components/schemas/NoSuchSchema'))->toBeNull();
});

it('cites the component for a pointer below a recorded schema that does not resolve', function (): void {
    $origin = resolveOrigin(
        'any.rule',
        pointer: '#/components/schemas/AddressFixtureData/properties/no-such-property',
    );

    expect(data_get($origin, 'component.class'))->toBe(AddressFixtureData::class)
        ->and(data_get($origin, 'stages'))->toBe([])
        ->and(data_get($origin, 'field'))->toBeNull();
});

it('cites the operation alone for an absent pointer inside it, without the record of a removed field', function (): void {
    OpenApiExtensions::transformDocument(static function (OA\OpenApi $document): void {
        foreach ($document->paths as $pathItem) {
            if ($pathItem->path === '/resolver/things') {
                $pathItem->get->summary = Generator::UNDEFINED;
            }
        }
    });

    $map = resolverMap();
    $origin = new FindingOriginResolver()->resolve(
        new Finding(
            ruleId: 'any.rule',
            severity: Severity::Improvable,
            message: 'message',
            location: new FindingLocation(jsonPointer: '#/paths/~1resolver~1things/get/summary'),
        ),
        $map,
    )?->toArray();

    // The map still holds the record of the summary that was built and then removed.
    expect($map->explain(THINGS_OPERATION . '/summary'))
        ->exists->toBeFalse()
        ->field->not->toBeNull()
        ->and(data_get($origin, 'operation.action'))->toBe(ResolverFixtureController::class . '::index')
        ->and(data_get($origin, 'field'))->toBeNull()
        ->and(data_get($origin, 'stages'))->toBe([]);
});

it('falls back to the route when the pointer leads nowhere, citing the operation only', function (): void {
    $origin = resolveOrigin(
        'summary.missing',
        uri: '/resolver/things',
        pointer: '#/no/such/pointer',
    );

    expect(data_get($origin, 'pointer'))->toBe(THINGS_OPERATION)
        ->and(data_get($origin, 'operation.action'))->toBe(ResolverFixtureController::class . '::index')
        ->and(data_get($origin, 'field'))->toBeNull()
        ->and(data_get($origin, 'stages'))->toBe([]);
});

// endregion

// region The route

it('finds the operation for either form of the route URI', function (string $uri): void {
    $origin = resolveOrigin('any.rule', uri: $uri);

    expect(data_get($origin, 'pointer'))->toBe(THINGS_OPERATION)
        ->and(data_get($origin, 'operation.action'))->toBe(ResolverFixtureController::class . '::index')
        ->and(data_get($origin, 'field'))->toBeNull()
        ->and(data_get($origin, 'stages'))->toBe([]);
})->with(['/resolver/things', 'resolver/things']);

it('cites nothing for a route the document has no operation for', function (string $uri, HttpMethod $method): void {
    expect(resolveOrigin('any.rule', uri: $uri, method: $method))->toBeNull();
})->with([
    'another verb' => ['/resolver/things', HttpMethod::Post],
    'no such path' => ['/resolver/nowhere', HttpMethod::Get],
    'a path whose operation pointer reads like another path item' => ['resolver/lone', HttpMethod::Get],
]);

it('cites nothing for a finding with neither pointer nor route', function (): void {
    expect(resolveOrigin('any.rule'))->toBeNull()
        ->and(resolveOrigin('any.rule', uri: '/resolver/things', method: null))->toBeNull();
});

// endregion

// region The member a rule is about

it('cites the member a listed rule is about', function (): void {
    $origin = resolveOrigin('deprecated.no-replacement', uri: '/resolver/things');

    expect(data_get($origin, 'pointer'))->toBe(THINGS_OPERATION . '/deprecated')
        ->and(data_get($origin, 'stages'))->toBe([PathsStage::class])
        ->and(data_get($origin, 'field'))->toMatchArray(['field' => 'deprecated', 'source' => 'docblock']);
});

it('cites the action only when the member a listed rule is about is missing', function (): void {
    $origin = resolveOrigin('summary.missing', uri: '/resolver/nested');

    expect(data_get($origin, 'pointer'))->toBe('/paths/~1resolver~1nested/get')
        ->and(data_get($origin, 'operation.action'))->toBe(ResolverFixtureController::class . '::nested')
        ->and(data_get($origin, 'field'))->toBeNull()
        ->and(data_get($origin, 'stages'))->toBe([]);
});

it('cites the action only for a rule that is not listed, whatever its name suggests', function (string $ruleId): void {
    // Both operations have the member these names point at, with a record.
    $origin = resolveOrigin($ruleId, uri: '/resolver/things');

    expect(data_get($origin, 'pointer'))->toBe(THINGS_OPERATION)
        ->and(data_get($origin, 'field'))->toBeNull()
        ->and(data_get($origin, 'stages'))->toBe([]);
})->with(['deprecated.attribute', 'summary.some-later-rule', 'externaldocs.invalid-url']);

it('cites nothing when the finding names a source location other than the operation\'s action', function (
    ?string $file,
    ?int $line,
    bool $cited,
): void {
    $method = new ReflectionMethod(ResolverFixtureController::class, 'index');
    $finding = new Finding(
        ruleId: 'any.rule',
        severity: Severity::Improvable,
        message: 'message',
        location: new FindingLocation(
            file: $file,
            line: $line === null ? null : $method->getStartLine() + $line,
            routeMethod: HttpMethod::Get,
            routeUri: 'resolver/things',
        ),
    );

    expect(new FindingOriginResolver()->resolve($finding, resolverMap()) !== null)->toBe($cited);
})->with([
    'the action itself' => [__FILE__, 0, true],
    'another method of the file' => [__FILE__, 9, false],
    'another file' => [__DIR__ . '/LintOriginTest.php', 0, false],
    'a file without a line' => [__FILE__, null, true],
    'no location' => [null, null, true],
]);

it('places a finding without a spec only when its file and line prove the action', function (
    ?string $file,
    ?int $line,
    ?string $pointer,
    bool $cited,
): void {
    // Discovery names every route it reads, so the map comes first and the finding names the
    // route as a rule reading the routes would.
    $map = resolverMap();
    $method = new ReflectionMethod(ResolverFixtureController::class, 'index');
    $finding = new Finding(
        ruleId: 'any.rule',
        severity: Severity::Improvable,
        message: 'message',
        location: new FindingLocation(
            file: $file,
            line: $line === null ? null : $method->getStartLine() + $line,
            routeName: RouteFacade::getRoutes()->match(Request::create('/resolver/things'))->getName(),
            routeMethod: HttpMethod::Get,
            routeUri: 'resolver/things',
            jsonPointer: $pointer,
        ),
    );

    $origin = new FindingOriginResolver()->resolveWithoutSpec($finding, ['default' => $map]);

    expect($origin?->toArray()['pointer'] ?? null)->toBe($cited ? THINGS_OPERATION : null);
})->with([
    'the action itself' => [__FILE__, 0, null, true],
    'another method of the file' => [__FILE__, 9, null, false],
    'another file' => [__DIR__ . '/LintOriginTest.php', 0, null, false],
    // Without both there is nothing to hold against the action, in whichever spec.
    'a file without a line' => [__FILE__, null, null, false],
    'a line without a file' => [null, 0, null, false],
    'no location' => [null, null, null, false],
    // A pointer says nothing without the document it points into.
    'a pointer the map resolves' => [__FILE__, 0, '#' . THINGS_OPERATION . '/summary', false],
]);

it('places a finding without a spec in none of no maps', function (): void {
    $finding = new Finding(
        ruleId: 'any.rule',
        severity: Severity::Improvable,
        message: 'message',
        location: new FindingLocation(
            file: __FILE__,
            line: 1,
            routeMethod: HttpMethod::Get,
            routeUri: 'resolver/things',
        ),
    );

    expect(new FindingOriginResolver()->resolveWithoutSpec($finding, []))->toBeNull();
});

it('places a finding without a spec only in a map that built the operation from its route', function (): void {
    // One action behind two routes of one path, each in a spec of its own: the maps name
    // different routes for the operation. A finding built from a route names it, so one that
    // names none is about an unnamed route, which neither operation was built from.
    RouteFacade::domain('one.example.test')
        ->get('/resolver/shared', [ResolverFixtureController::class, 'nested'])
        ->middleware('resolver.one')
        ->name('resolver.one');
    RouteFacade::domain('two.example.test')
        ->get('/resolver/shared', [ResolverFixtureController::class, 'nested'])
        ->middleware('resolver.two')
        ->name('resolver.two');
    config()->set('openapi.specs', [
        'one' => ['match' => ['middleware' => 'resolver.one']],
        'two' => ['match' => ['middleware' => 'resolver.two']],
    ]);
    app()->forgetScopedInstances();

    $orchestrator = app(OpenApiGenerationOrchestrator::class);
    $maps = ['one' => $orchestrator->explainOne('one'), 'two' => $orchestrator->explainOne('two')];
    $method = new ReflectionMethod(ResolverFixtureController::class, 'nested');
    $finding = static fn(?string $routeName): Finding => new Finding(
        ruleId: 'any.rule',
        severity: Severity::Improvable,
        message: 'message',
        location: new FindingLocation(
            file: __FILE__,
            line: (int) $method->getStartLine(),
            routeName: $routeName,
            routeMethod: HttpMethod::Get,
            routeUri: 'resolver/shared',
        ),
    );
    $resolver = new FindingOriginResolver();
    $route = static fn(?string $routeName, array $maps): ?string => data_get(
        $resolver->resolveWithoutSpec($finding($routeName), $maps)?->toArray(),
        'operation.route',
    );

    expect($route(null, ['one' => $maps['one']]))->toBeNull()
        ->and($route(null, $maps))->toBeNull()
        ->and($route('resolver.one', $maps))->toBe('resolver.one')
        ->and($route('resolver.two', $maps))->toBe('resolver.two')
        ->and($route('resolver.two', ['one' => $maps['one']]))->toBeNull()
        ->and($route('resolver.elsewhere', $maps))->toBeNull();
});

it('looks a listed rule up under the member it reports on', function (string $ruleId, string $member): void {
    expect(data_get(resolveOrigin($ruleId, uri: '/resolver/complete'), 'pointer'))
        ->toBe("/paths/~1resolver~1complete/get/{$member}");
})->with([
    ['summary.missing', 'summary'],
    ['operation.summary-equals-description', 'summary'],
    ['operation.description-missing', 'description'],
    ['operation.id-missing', 'operationId'],
    ['operation.id-invalid-chars', 'operationId'],
    ['operation.id-naming-inconsistent', 'operationId'],
    ['operation.id-duplicate', 'operationId'],
    ['operation.tag-missing', 'tags'],
    ['operation.security-missing', 'security'],
    ['security.invalid-scope', 'security'],
    ['security.scheme-undefined', 'security'],
    ['deprecated.no-replacement', 'deprecated'],
    ['deprecated.no-sunset-date', 'deprecated'],
]);

it('lists only registered operation rules, each under a derived operation field', function (): void {
    $operationRules = array_map(
        static fn(Rule $rule): string => $rule->id,
        array_filter(
            app(RuleRegistry::class)->all(),
            static fn(Rule $rule): bool => $rule instanceof OperationRule,
        ),
    );

    expect(array_keys(FindingOriginResolver::OPERATION_MEMBERS))
        ->toHaveCount(13)
        ->each->toBeIn($operationRules)
        ->and(FindingOriginResolver::OPERATION_MEMBERS)
        ->each->toBeIn(['summary', 'description', 'operationId', 'tags', 'security', 'deprecated'])
        ->not->toHaveKeys(['deprecated.attribute', 'externaldocs.invalid-url']);
});

// endregion
