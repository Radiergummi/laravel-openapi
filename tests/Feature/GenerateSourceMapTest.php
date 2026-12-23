<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Routing\Controller;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route as RouteFacade;
use LogicException;
use Radiergummi\OpenApi\Attributes\Summary;
use Radiergummi\OpenApi\Plugins\SpatieData\Support\SchemaFromDataClass;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\SecurityStage;
use Radiergummi\OpenApi\Support\Provenance\JsonPointer;
use Radiergummi\OpenApi\Support\Provenance\SourceMapRecorder;
use Radiergummi\OpenApi\Tests\Fixtures\AddressFixtureData;
use ReflectionMethod;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

use function array_filter;
use function array_keys;
use function array_search;
use function array_values;
use function dirname;
use function error_reporting;
use function file_exists;
use function file_get_contents;
use function is_array;
use function json_decode;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

use const JSON_THROW_ON_ERROR;

uses()->group('openapi');

class SourceMapAddressController extends Controller
{
    #[Summary('Find one address')]
    public function show(string $address): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }

    public function index(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }

    public function unnamed(): AddressFixtureData
    {
        return AddressFixtureData::from(['street' => 'x', 'city' => 'y']);
    }
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/laravel-openapi-source-map-' . uniqid('', true);
    mkdir($this->directory);

    RouteFacade::get('/api/addresses/{address}', [SourceMapAddressController::class, 'show'])
        ->name('addresses.show');
    RouteFacade::get('/api/addresses', [SourceMapAddressController::class, 'index'])
        ->name('addresses.index')
        ->middleware('auth:sanctum');
});

afterEach(function (): void {
    File::deleteDirectory($this->directory);
});

/**
 * @param array<string, mixed> $options
 *
 * @return array{exit: int, output: string}
 */
function generateWithOptions(array $options): array
{
    $exit = Artisan::call('openapi:generate', $options);

    return ['exit' => $exit, 'output' => Artisan::output()];
}

/**
 * @return array<string, mixed>
 */
function readSourceMap(string $documentPath): array
{
    return json_decode(
        (string) file_get_contents($documentPath . '.map.json'),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );
}

/**
 * The pointer of every scalar and every empty container, which is what the recorder calls a leaf.
 *
 * @param array<array-key, mixed> $node
 * @param list<int|string>        $tokens
 *
 * @return list<string>
 */
function leafPointers(array $node, array $tokens = []): array
{
    if ($node === []) {
        return [JsonPointer::fromTokens($tokens)];
    }

    $pointers = [];

    foreach ($node as $key => $value) {
        $pointers = is_array($value)
            ? [...$pointers, ...leafPointers($value, [...$tokens, $key])]
            : [...$pointers, JsonPointer::fromTokens([...$tokens, $key])];
    }

    return $pointers;
}

/**
 * A fixture in which every writing stage has something to do: a config override rewrites a
 * summary and an authenticated route brings a security scheme.
 */
function useOverrideAndSecurityFixture(): void
{
    config()->set('openapi.overrides', [
        'addresses.show' => ['summary' => 'Summary from config'],
    ]);
}

// region The document is not affected

it('writes the same document bytes with and without the flag', function (string $format): void {
    useOverrideAndSecurityFixture();

    $plain = "{$this->directory}/plain.{$format}";
    $mapped = "{$this->directory}/mapped.{$format}";

    expect(generateWithOptions(['--output' => $plain, '--format' => $format])['exit'])->toBe(0)
        ->and(generateWithOptions(['--output' => $mapped, '--format' => $format, '--source-map' => true])['exit'])
        ->toBe(0)
        ->and(file_exists("{$mapped}.map.json"))->toBeTrue()
        ->and(file_get_contents($mapped))->toBe(file_get_contents($plain));

    // The fixture is only worth something if these stages did write.
    $stages = readSourceMap($mapped)['stages'];

    expect($stages)->toContain(OverridesStage::class, SecurityStage::class, PathsStage::class);
})->with(['yaml', 'json']);

it('writes the same document bytes for every spec of a multi-spec run', function (): void {
    useOverrideAndSecurityFixture();

    $paths = [];

    foreach (['plain', 'mapped'] as $run) {
        config([
            'openapi.output_path' => "{$this->directory}/{$run}-default.yaml",
            'openapi.specs' => [
                'one' => [
                    'match' => ['prefix' => 'api/addresses/*'],
                    'output_path' => "{$this->directory}/{$run}-one.yaml",
                ],
                'list' => [
                    'match' => ['prefix' => 'api/addresses'],
                    'output_path' => "{$this->directory}/{$run}-list.yaml",
                ],
            ],
        ]);
        app()->forgetScopedInstances();

        expect(generateWithOptions($run === 'mapped' ? ['--source-map' => true] : [])['exit'])->toBe(0);
    }

    foreach (['default', 'one', 'list'] as $spec) {
        expect(file_get_contents("{$this->directory}/mapped-{$spec}.yaml"))
            ->toBe(file_get_contents("{$this->directory}/plain-{$spec}.yaml"))
            ->and(file_exists("{$this->directory}/plain-{$spec}.yaml.map.json"))->toBeFalse();

        $paths[$spec] = array_keys(readSourceMap("{$this->directory}/mapped-{$spec}.yaml")['operations']);
    }

    expect(readSourceMap("{$this->directory}/mapped-one.yaml"))
        ->toMatchArray(['spec' => 'one', 'document' => 'mapped-one.yaml'])
        ->and($paths['one'])->toBe(['/paths/~1api~1addresses~1{address}/get'])
        ->and($paths['list'])->toBe(['/paths/~1api~1addresses/get'])
        ->and($paths['default'])->toEqualCanonicalizing([...$paths['one'], ...$paths['list']]);
});

it('writes no map and leaves the recorder off without the flag', function (): void {
    $path = "{$this->directory}/openapi.yaml";

    expect(generateWithOptions(['--output' => $path])['exit'])->toBe(0)
        ->and(file_exists($path))->toBeTrue()
        ->and(File::files($this->directory))->toHaveCount(1)
        ->and(app(SourceMapRecorder::class)->recording)->toBeFalse();
});

// endregion

// region What the map holds

it('maps every leaf of the written document to exactly one stage', function (string $format): void {
    useOverrideAndSecurityFixture();

    $path = "{$this->directory}/openapi.{$format}";

    expect(generateWithOptions(['--output' => $path, '--format' => $format, '--source-map' => true])['exit'])
        ->toBe(0);

    $content = (string) file_get_contents($path);
    $document = $format === 'json'
        ? json_decode($content, associative: true, flags: JSON_THROW_ON_ERROR)
        : Yaml::parse($content);
    $map = readSourceMap($path);

    expect(array_keys($map['values']))->toBe(leafPointers($document))
        ->and($map['values'])->not->toBeEmpty()
        ->each->toBeInt()->toBeIn(array_keys($map['stages']))
        ->and($map['stages'])->toBe(array_values(array_unique($map['stages'])));
})->with(['yaml', 'json']);

it('heads the map with its version, spec and document', function (): void {
    $path = "{$this->directory}/openapi.yaml";
    generateWithOptions(['--output' => $path, '--source-map' => true]);

    $map = readSourceMap($path);

    expect(array_keys($map))->toBe(['version', 'spec', 'document', 'stages', 'values', 'operations', 'components'])
        ->and($map['version'])->toBe(1)
        ->and($map['spec'])->toBe('default')
        ->and($map['document'])->toBe('openapi.yaml')
        ->and((string) file_get_contents("{$path}.map.json"))->toEndWith("}\n")
        ->toContain('"/paths/~1api~1addresses/get"');
});

it('records the action and the derived fields of an operation', function (): void {
    $path = "{$this->directory}/openapi.yaml";
    generateWithOptions(['--output' => $path, '--source-map' => true]);

    $map = readSourceMap($path);
    $operation = $map['operations']['/paths/~1api~1addresses~1{address}/get'];
    $summary = array_values(array_filter(
        $operation['fields'],
        static fn(array $field): bool => $field['field'] === 'summary',
    ));

    expect(array_keys($operation))->toBe(['action', 'file', 'line', 'route', 'fields'])
        ->and($operation['action'])->toBe(SourceMapAddressController::class . '::show')
        // The test file is outside Testbench's project root, so it has no relative form.
        ->and($operation['file'])->toBe(__FILE__)
        ->and($operation['line'])
        ->toBe(new ReflectionMethod(SourceMapAddressController::class, 'show')->getStartLine())
        ->and($operation['route'])->toBe('addresses.show')
        ->and($summary)->toBe([[
            'field' => 'summary',
            'value' => 'Find one address',
            'source' => '#[Summary] (method)',
            'reason' => 'author override',
            'supersededBy' => ["convention 'Show SourceMapAddress'"],
            'changedBy' => null,
        ]])
        ->and($map['stages'][$map['values']['/paths/~1api~1addresses~1{address}/get/summary']])
        ->toBe(PathsStage::class);
});

it('records class and producer of a component schema', function (): void {
    $path = "{$this->directory}/openapi.yaml";
    generateWithOptions(['--output' => $path, '--source-map' => true]);

    expect(readSourceMap($path)['components'])->toBe([
        'AddressFixtureData' => [
            'key' => 'AddressFixtureData',
            'class' => AddressFixtureData::class,
            'producer' => SchemaFromDataClass::class,
            'degraded' => false,
            'reason' => null,
            'supersededBy' => [],
        ],
    ]);
});

it('names what rewrote a derived field after it was built', function (): void {
    useOverrideAndSecurityFixture();

    $path = "{$this->directory}/openapi.yaml";
    generateWithOptions(['--output' => $path, '--source-map' => true]);

    $map = readSourceMap($path);
    $pointer = '/paths/~1api~1addresses~1{address}/get';
    $summary = array_values(array_filter(
        $map['operations'][$pointer]['fields'],
        static fn(array $field): bool => $field['field'] === 'summary',
    ))[0];

    expect($summary['value'])->toBe('Find one address')
        ->and($summary['changedBy'])->toBe(OverridesStage::class)
        ->and($map['values']["{$pointer}/summary"])
        ->toBe(array_search(OverridesStage::class, $map['stages'], strict: true));
});

it('writes null for the action of a closure route', function (): void {
    RouteFacade::get('/api/closure', static fn(): array => [])->name('closure');

    $path = "{$this->directory}/openapi.yaml";

    expect(generateWithOptions(['--output' => $path, '--source-map' => true])['exit'])->toBe(0)
        ->and(readSourceMap($path)['operations']['/paths/~1api~1closure/get'])
        ->toMatchArray(['action' => null, 'route' => 'closure', 'file' => __FILE__]);
});

it('writes null for the name Laravel generates for an unnamed route', function (): void {
    $route = RouteFacade::get('/api/unnamed', [SourceMapAddressController::class, 'unnamed']);
    // Compiling the route collection, as `route:cache` does, names every unnamed route at random.
    $routes = RouteFacade::getRoutes();
    assert($routes instanceof RouteCollection);
    $routes->toSymfonyRouteCollection();

    $path = "{$this->directory}/openapi.yaml";
    generateWithOptions(['--output' => $path, '--source-map' => true]);

    expect($route->getName())->toStartWith('generated::')
        ->and(readSourceMap($path)['operations']['/paths/~1api~1unnamed/get'])
        ->toMatchArray(['action' => SourceMapAddressController::class . '::unnamed', 'route' => null])
        ->and((string) file_get_contents("{$path}.map.json"))->not->toContain('generated::');
});

it('writes the file of an action below the project root relative to it', function (): void {
    // Testbench's project root is its skeleton, which holds none of these fixtures. Move it to
    // the package, so that this file lies below it.
    app()->setBasePath(dirname(__DIR__, 2));

    $path = "{$this->directory}/openapi.yaml";
    generateWithOptions(['--output' => $path, '--source-map' => true]);

    expect(readSourceMap($path)['operations']['/paths/~1api~1addresses/get']['file'])
        ->toBe('tests/Feature/GenerateSourceMapTest.php')
        ->and((string) file_get_contents("{$path}.map.json"))->not->toContain(dirname(__DIR__, 2));
});

it('writes the same map bytes on every run', function (): void {
    useOverrideAndSecurityFixture();

    $path = "{$this->directory}/openapi.yaml";

    generateWithOptions(['--output' => $path, '--source-map' => true]);
    $first = file_get_contents("{$path}.map.json");

    generateWithOptions(['--output' => $path, '--source-map' => true]);

    expect(file_get_contents("{$path}.map.json"))->toBe($first)
        ->and($first)->not->toContain($this->directory);
});

// endregion

// region Where the map goes

it('refuses a document that goes to standard output, before generating anything', function (): void {
    $result = generateWithOptions(['--output' => '-', '--source-map' => true]);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('--source-map needs a file')
        ->not->toContain('openapi:')
        ->and(File::files($this->directory))->toBe([])
        ->and(app(SourceMapRecorder::class)->recording)->toBeFalse();
});

it('refuses a run in which any spec is configured to go to standard output', function (): void {
    config([
        'openapi.output_path' => "{$this->directory}/openapi.yaml",
        'openapi.specs' => ['piped' => ['match' => ['prefix' => 'api/*'], 'output_path' => '-']],
    ]);
    app()->forgetScopedInstances();

    $result = generateWithOptions(['--source-map' => true]);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('--source-map needs a file')->toContain("'piped'")
        // The spec before it in the run was not written either.
        ->and(File::files($this->directory))->toBe([]);
});

it('fails and names the file when the map cannot be written', function (): void {
    $path = "{$this->directory}/openapi.yaml";
    mkdir("{$path}.map.json");

    $result = generateWithOptions(['--output' => $path, '--source-map' => true]);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('Failed to write the source map')
        ->toContain("{$path}.map.json");
});

it('fails when a write reports failure without raising a warning', function (string $target): void {
    $path = "{$this->directory}/openapi.yaml";

    // A target that cannot be written although its directory can.
    mkdir($target === 'map' ? "{$path}.map.json" : $path);

    // Where warnings are not turned into exceptions, the return value is all that tells.
    $reporting = error_reporting(0);

    try {
        $result = generateWithOptions(['--output' => $path, '--source-map' => true]);
    } finally {
        error_reporting($reporting);
    }

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain('Could not write to ' . ($target === 'map' ? "{$path}.map.json" : $path));
})->with(['document', 'map']);

it('prints the refusal on the error stream, leaving standard output to the document', function (): void {
    $errors = new BufferedOutput();
    $output = new class ($errors) extends BufferedOutput implements ConsoleOutputInterface {
        public function __construct(private OutputInterface $errors)
        {
            parent::__construct();
        }

        public function getErrorOutput(): OutputInterface
        {
            return $this->errors;
        }

        public function setErrorOutput(OutputInterface $error): void
        {
            $this->errors = $error;
        }

        public function section(): ConsoleSectionOutput
        {
            throw new LogicException('Sections are not used by the command.');
        }
    };

    $exit = Artisan::call('openapi:generate', ['--output' => '-', '--source-map' => true], $output);

    expect($exit)->toBe(1)
        ->and($output->fetch())->toBe('')
        ->and($errors->fetch())->toContain('--source-map needs a file');
});

it('works together with the other flags', function (array $options): void {
    $path = "{$this->directory}/openapi.yaml";

    expect(generateWithOptions(['--output' => $path, '--source-map' => true, ...$options])['exit'])->toBe(0)
        ->and(readSourceMap($path)['version'])->toBe(1);
})->with([
    '--no-validate' => [['--no-validate' => true]],
    '--explain' => [['--explain' => true]],
]);

it('says where the map was written', function (): void {
    $path = "{$this->directory}/openapi.yaml";

    expect(generateWithOptions(['--output' => $path, '--source-map' => true])['output'])
        ->toContain("{$path}.map.json");
});

// endregion
