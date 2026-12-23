<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature\Lint;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route as RouteFacade;
use Radiergummi\OpenApi\Attributes\Description;
use Radiergummi\OpenApi\Attributes\ExternalDocs;
use Radiergummi\OpenApi\Attributes\Spec;
use Radiergummi\OpenApi\Attributes\Summary;
use Radiergummi\OpenApi\Attributes\Webhook;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintOptions;
use Radiergummi\OpenApi\Lint\LintRunner;
use Radiergummi\OpenApi\Plugins\SpatieData\Support\SchemaFromDataClass;
use Radiergummi\OpenApi\Support\Generator\Stages\ComponentsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\RootStage;
use Radiergummi\OpenApi\Support\Provenance\SourceMapRecorder;
use Radiergummi\OpenApi\Tests\Fixtures\AddressFixtureData;
use ReflectionMethod;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function json_decode;
use function ksort;

use const JSON_THROW_ON_ERROR;

uses()->group('openapi', 'lint');

class OriginAddressController extends Controller
{
    #[Summary('Find one address')]
    #[Description('Find one address')]
    public function show(string $address): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }

    #[Summary('Summary as built')]
    #[Description('Summary from config')]
    public function overridden(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }

    /**
     * @return array{tags: list<string>}
     */
    public function inline(): array
    {
        return ['tags' => []];
    }

    public function untyped(): mixed
    {
        return null;
    }

    public function untypedOnAnotherDomain(): mixed
    {
        return null;
    }

    #[Spec('pinned')]
    public function pinned(): mixed
    {
        return null;
    }

    #[Webhook(name: 'address.changed')]
    public function changed(): mixed
    {
        return null;
    }
}

#[ExternalDocs(url: 'not a url')]
class OriginDocumentedController extends Controller
{
    #[ExternalDocs(url: 'https://example.com/method')]
    public function index(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }
}

beforeEach(function (): void {
    RouteFacade::get('/api/origin/addresses/{address}', [OriginAddressController::class, 'show'])
        ->name('origin.addresses.show');
    RouteFacade::get('/api/origin/overridden', [OriginAddressController::class, 'overridden'])
        ->name('origin.overridden');
    RouteFacade::get('/api/origin/inline', [OriginAddressController::class, 'inline']);
    // A second path whose key is the first one's operation pointer read as shorthand.
    RouteFacade::get('/api/origin/a/b', [OriginAddressController::class, 'untyped']);
    RouteFacade::get('/api/origin/a/b/get', [OriginAddressController::class, 'show']);
    RouteFacade::post('/api/origin/hooks', [OriginAddressController::class, 'changed']);
    RouteFacade::get('/api/origin/documented', [OriginDocumentedController::class, 'index']);
    RouteFacade::get('/api/origin/closure', static fn(): mixed => null);
});

/**
 * @param array<string, mixed> $options
 */
function lintWithOrigins(array $options = []): string
{
    Artisan::call('openapi:lint', ['--level' => 'max', '--uri' => 'api/origin/*', ...$options]);

    return Artisan::output();
}

/**
 * @param array<string, mixed> $options
 *
 * @return list<array<string, mixed>>
 */
function lintFindingsAsJson(array $options = []): array
{
    $payload = json_decode(
        lintWithOrigins(['--format' => 'json', ...$options]),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    return $payload['findings'];
}

/**
 * The single finding of a rule on a route (matched in either URI form) or at a pointer.
 *
 * @param list<array<string, mixed>> $findings
 *
 * @return array<string, mixed>
 */
function findingAt(array $findings, string $ruleId, ?string $uri = null, ?string $pointer = null): array
{
    $matches = array_values(array_filter(
        $findings,
        static fn(array $finding): bool => $finding['rule_id'] === $ruleId
            && ($uri === null || ltrim((string) $finding['location']['routeUri'], '/') === $uri)
            && ($pointer === null || $finding['location']['jsonPointer'] === $pointer),
    ));

    expect($matches)->toHaveCount(1, "{$ruleId} at " . ($uri ?? $pointer));

    return $matches[0];
}

// region With --explain

it('cites the action behind an operation-scoped finding, with file and line', function (): void {
    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'response.no-error',
        uri: 'api/origin/addresses/{address}',
    );

    expect($finding['origin'])->toBe([
        'pointer' => '/paths/~1api~1origin~1addresses~1{address}/get',
        'stages' => [],
        'operation' => [
            'action' => OriginAddressController::class . '::show',
            'file' => __FILE__,
            'line' => new ReflectionMethod(OriginAddressController::class, 'show')->getStartLine(),
            'route' => 'origin.addresses.show',
        ],
        'field' => null,
        'component' => null,
    ]);
});

it('cites the winning source of the derived field a finding is about', function (): void {
    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'operation.summary-equals-description',
        uri: 'api/origin/addresses/{address}',
    );

    expect($finding['origin']['pointer'])->toBe('/paths/~1api~1origin~1addresses~1{address}/get/summary')
        ->and($finding['origin']['stages'])->toBe([PathsStage::class])
        ->and($finding['origin']['operation']['action'])->toBe(OriginAddressController::class . '::show')
        ->and($finding['origin']['field'])->toMatchArray([
            'field' => 'summary',
            'value' => 'Find one address',
            'source' => '#[Summary] (method)',
            'reason' => 'author override',
            'changedBy' => null,
        ])
        ->and($finding['origin']['field']['supersededBy'])->not->toBeEmpty();
});

it('says what changed a derived field after its record was taken', function (): void {
    config()->set('openapi.overrides', [
        'origin.overridden' => ['summary' => 'Summary from config'],
    ]);

    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'operation.summary-equals-description',
        uri: 'api/origin/overridden',
    );

    expect($finding['origin']['stages'])->toBe([OverridesStage::class])
        ->and($finding['origin']['field']['value'])->toBe('Summary as built')
        ->and($finding['origin']['field']['source'])->toBe('#[Summary] (method)')
        ->and($finding['origin']['field']['changedBy'])->toBe(OverridesStage::class)
        ->and(lintWithOrigins(['--explain' => true, '--format' => 'github']))
        ->toContain('summary from #[Summary] (method) (author override), as built, before OverridesStage changed it');
});

it('cites key, source class and producer of a component schema', function (): void {
    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'field.description-missing',
        pointer: '#/components/schemas/AddressFixtureData/properties/street',
    );

    expect($finding['origin'])->toBe([
        'pointer' => '/components/schemas/AddressFixtureData/properties/street',
        'stages' => [ComponentsStage::class],
        'operation' => null,
        'field' => null,
        'component' => [
            'key' => 'AddressFixtureData',
            'class' => AddressFixtureData::class,
            'producer' => SchemaFromDataClass::class,
            'degraded' => false,
            'reason' => null,
            'supersededBy' => [],
        ],
    ]);
});

it('cites only the operation for a pointer the document does not resolve', function (): void {
    // The lint tree's pointer for a response body field skips `content/<media type>/schema`.
    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'field.description-missing',
        pointer: '#/paths/~1api~1origin~1inline/get/responses/200/properties/tags',
    );

    expect($finding['origin']['operation']['action'])->toBe(OriginAddressController::class . '::inline')
        ->and($finding['origin']['field'])->toBeNull()
        ->and($finding['origin']['component'])->toBeNull()
        ->and($finding['origin']['stages'])->toBe([]);
});

it('cites the stage alone where the map has nothing finer', function (): void {
    $finding = findingAt(lintFindingsAsJson(['--explain' => true]), 'info.metadata-incomplete');

    expect($finding['origin'])->toBe([
        'pointer' => '/info',
        'stages' => [RootStage::class],
        'operation' => null,
        'field' => null,
        'component' => null,
    ]);
});

it('cites the route of a per-route finding and not the path its pointer reads like', function (): void {
    // `operation.return-type-missing` carries the URI without its leading slash, and the
    // shorthand reading of `/paths/api/origin/a/b/get` is the path item `/api/origin/a/b/get`.
    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'operation.return-type-missing',
        uri: 'api/origin/a/b',
    );

    expect($finding['location']['routeUri'])->toBe('api/origin/a/b')
        ->and($finding['origin']['pointer'])->toBe('/paths/~1api~1origin~1a~1b/get')
        ->and($finding['origin']['operation']['action'])
        ->toBe(OriginAddressController::class . '::untyped');
});

it('cites the action only for a rule that reads more than one source of a field', function (): void {
    // The invalid URL is the class-level attribute; the field record describes the method-level
    // one, which won and is valid.
    $finding = findingAt(
        lintFindingsAsJson(['--explain' => true]),
        'externaldocs.invalid-url',
        uri: 'api/origin/documented',
    );

    expect($finding['origin']['operation']['action'])->toBe(OriginDocumentedController::class . '::index')
        ->and($finding['origin']['field'])->toBeNull()
        ->and($finding['origin']['stages'])->toBe([]);
});

it('leaves a finding without pointer and route as it is', function (): void {
    config()->set('openapi.overrides', ['origin.no-such-route' => ['summary' => 'x']]);

    $findings = lintFindingsAsJson(['--explain' => true]);
    $preBuild = findingAt($findings, 'overrides.unused');

    expect($preBuild['spec'])->toBeNull()
        ->and($preBuild)->not->toHaveKey('origin');
});

it('handles webhook and closure operations without inventing an action', function (): void {
    $result = app(LintRunner::class)->run(new LintOptions(level: 'max', explainOrigins: true));

    $webhook = array_values(array_filter(
        $result->findings,
        static fn(Finding $finding): bool => $finding->location->routeUri === null
            && str_contains((string) $finding->location->jsonPointer, 'webhooks'),
    ));
    $closure = array_values(array_filter(
        $result->findings,
        static fn(Finding $finding): bool => ltrim((string) $finding->location->routeUri, '/')
            === 'api/origin/closure',
    ));

    expect($webhook)->not->toBeEmpty()
        ->and($closure)->not->toBeEmpty();

    foreach ($webhook as $finding) {
        expect($finding->origin?->toArray()['field'] ?? null)->toBeNull();
    }

    foreach ($closure as $finding) {
        $operation = $finding->origin?->toArray()['operation'];

        expect($operation)->toMatchArray(['action' => null, 'file' => __FILE__])
            ->and($finding->origin?->lines()[0])->toStartWith('closure, ' . __FILE__ . ':');
    }
});

it('resolves each finding against its own spec\'s map', function (): void {
    // `#[Spec]` takes the route out of the default spec, so each map lacks the other's route.
    RouteFacade::get('/api/origin/pinned', [OriginAddressController::class, 'pinned']);
    config()->set('openapi.specs', ['pinned' => ['match' => ['prefix' => 'no/such/prefix/*']]]);
    app()->forgetScopedInstances();

    $findings = lintFindingsAsJson(['--explain' => true]);
    $pinned = findingAt($findings, 'operation.return-type-missing', uri: 'api/origin/pinned');
    $shared = findingAt($findings, 'operation.return-type-missing', uri: 'api/origin/a/b');

    expect($pinned['spec'])->toBe('pinned')
        ->and($pinned['origin']['operation']['action'])
        ->toBe(OriginAddressController::class . '::pinned')
        ->and($shared['spec'])->toBe('default')
        ->and($shared['origin']['operation']['action'])
        ->toBe(OriginAddressController::class . '::untyped');
});

it('cites nothing for a route whose operation was built from another route', function (): void {
    // Two domains, one path and method: the document holds one operation for both routes.
    RouteFacade::domain('one.example.test')
        ->get('/api/origin/domain', [OriginAddressController::class, 'untyped']);
    RouteFacade::domain('two.example.test')
        ->get('/api/origin/domain', [OriginAddressController::class, 'untypedOnAnotherDomain']);

    $origins = [];

    foreach (lintFindingsAsJson(['--explain' => true]) as $finding) {
        if (
            $finding['rule_id'] === 'operation.return-type-missing'
            && $finding['location']['routeUri'] === 'api/origin/domain'
        ) {
            $action = $finding['location']['line']
                === new ReflectionMethod(OriginAddressController::class, 'untyped')->getStartLine()
                ? 'untyped'
                : 'untypedOnAnotherDomain';
            $origins[$action] = $finding['origin']['operation']['action'] ?? null;
        }
    }

    ksort($origins);

    // The route the operation was built from keeps its origin; the other one gets none of it.
    expect(array_keys($origins))->toBe(['untyped', 'untypedOnAnotherDomain'])
        ->and(array_values(array_filter($origins)))->toHaveCount(1)
        ->and($origins['untyped'] ?? OriginAddressController::class . '::untyped')
        ->toBe(OriginAddressController::class . '::untyped')
        ->and($origins['untypedOnAnotherDomain'] ?? OriginAddressController::class . '::untypedOnAnotherDomain')
        ->toBe(OriginAddressController::class . '::untypedOnAnotherDomain');
});

it('reports the same findings with and without origins', function (): void {
    $withOrigins = array_map(
        static function (array $finding): array {
            unset($finding['origin']);

            return $finding;
        },
        lintFindingsAsJson(['--explain' => true]),
    );

    expect($withOrigins)->toBe(lintFindingsAsJson());
});

it('prints the origin in every format that prints findings', function (string $format, string $marker): void {
    $action = OriginAddressController::class . '::show';

    expect(lintWithOrigins(['--explain' => true, '--format' => $format]))
        ->toContain($marker)
        ->toContain($action);
})->with([
    'cli' => ['cli', 'origin: '],
    'github' => ['github', ' Origin: '],
    'markdown' => ['markdown', ' Origin: '],
]);

it('does not fail on a coverage format, which carries no finding text', function (string $format): void {
    expect(lintWithOrigins(['--explain' => true, '--format' => $format]))
        ->not->toContain(OriginAddressController::class . '::show');
})->with(['cobertura', 'lcov']);

it('ignores the flag where no findings are printed', function (array $options): void {
    $exitCode = Artisan::call('openapi:lint', ['--explain' => true, '--uri' => 'api/origin/*', ...$options]);

    expect($exitCode)->toBeInt()
        ->and(Artisan::output())->not->toContain('origin: ')
        ->and(app(SourceMapRecorder::class)->recording)->toBeFalse();
})->with([
    '--list' => [['--list' => true]],
    '--check' => [['--check' => true, '--only' => 'summary.missing']],
    '--fix' => [['--fix' => true, '--only' => 'summary.missing']],
]);

// endregion

// region Without --explain

it('adds nothing to any format without the flag', function (string $format): void {
    expect(lintWithOrigins(['--format' => $format]))
        ->not->toContain('origin: ')
        ->not->toContain('"origin"')
        ->not->toContain('Origin: ')
        ->not->toContain('written by');
})->with(['cli', 'json', 'github', 'markdown']);

it('leaves the recorder off and every finding without an origin', function (): void {
    $result = app(LintRunner::class)->run(new LintOptions(level: 'max', uriGlob: 'api/origin/*'));

    expect($result->findings)->not->toBeEmpty()
        ->and(array_filter(
            $result->findings,
            static fn(Finding $finding): bool => $finding->origin !== null,
        ))->toBe([])
        ->and(app(SourceMapRecorder::class)->recording)->toBeFalse();
});

it('records only when asked to', function (): void {
    app(LintRunner::class)->run(new LintOptions(uriGlob: 'api/origin/*', explainOrigins: true));

    expect(app(SourceMapRecorder::class)->recording)->toBeTrue();
});

// endregion
