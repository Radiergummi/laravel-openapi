<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route as RouteFacade;
use OpenApi\Annotations as OA;
use Radiergummi\OpenApi\Attributes\Summary;
use Radiergummi\OpenApi\Extensions\OpenApiExtensions;
use Radiergummi\OpenApi\Support\Generator\OpenApiGenerationOrchestrator;
use Radiergummi\OpenApi\Support\Generator\Stages\ComponentsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\RootStage;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Support\Provenance\SourceMapRecorder;
use Radiergummi\OpenApi\Tests\Fixtures\AddressFixtureData;

use function json_decode;

uses()->group('openapi');

class ExplainAddressController extends Controller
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
}

beforeEach(function (): void {
    RouteFacade::get('/api/addresses/{address}', [ExplainAddressController::class, 'show'])
        ->name('addresses.show');
    RouteFacade::get('/api/addresses', [ExplainAddressController::class, 'index'])
        ->name('addresses.index');
});

/**
 * @param array<string, mixed> $options
 *
 * @return array{exit: int, output: string}
 */
function explain(string $pointer, array $options = []): array
{
    $exit = Artisan::call('openapi:explain', ['pointer' => $pointer, ...$options]);

    return ['exit' => $exit, 'output' => Artisan::output()];
}

/**
 * @return array<string, mixed>
 */
function explainJson(string $pointer): array
{
    return json_decode(explain($pointer, ['--json' => true])['output'], associative: true, flags: JSON_THROW_ON_ERROR);
}

it('explains a derived operation field down to the attribute that won', function (): void {
    $result = explain('/paths/api/addresses/{address}/get/summary');

    expect($result['exit'])->toBe(0)
        ->and($result['output'])
        ->toContain('Pointer: /paths/~1api~1addresses~1{address}/get/summary')
        ->toContain('value: "Find one address"')
        ->toContain('PathsStage')
        ->toContain('action: ' . ExplainAddressController::class . '::show')
        ->toContain('declared at: ' . __FILE__ . ':')
        ->toContain('route: addresses.show')
        ->toContain('Field summary:')
        ->toContain('#[Summary]')
        ->toContain('superseded: convention');
});

it('accepts the escaped fragment form of the same pointer', function (): void {
    $entry = explainJson('#/paths/~1api~1addresses~1{address}/get/summary');

    expect($entry['exists'])->toBeTrue()
        ->and($entry['value'])->toBe('Find one address')
        ->and($entry['operation']['route'])->toBe('addresses.show');
});

it('attributes a config override to the overrides stage and marks the built record stale', function (): void {
    config()->set('openapi.overrides', [
        'addresses.show' => ['summary' => 'Summary from config'],
    ]);

    $entry = explainJson('/paths/api/addresses/{address}/get/summary');
    $text = explain('/paths/api/addresses/{address}/get/summary')['output'];

    expect($entry['value'])->toBe('Summary from config')
        ->and($entry['stages'])->toBe([['stage' => OverridesStage::class, 'values' => 1]])
        ->and($entry['earlierStages'])->toBe([PathsStage::class])
        ->and($entry['field']['changedBy'])->toBe(OverridesStage::class)
        ->and($text)->toContain('Field summary (as built, before OverridesStage changed it):');
});

it('marks the built record stale when an operation transformer rewrote the field', function (): void {
    OpenApiExtensions::transformOperation(static function (OA\Operation $operation): void {
        $operation->summary = 'Summary from a transformer';
    });

    try {
        $entry = explainJson('/paths/api/addresses/{address}/get/summary');
        $text = explain('/paths/api/addresses/{address}/get/summary')['output'];
    } finally {
        OpenApiExtensions::flush();
    }

    expect($entry['value'])->toBe('Summary from a transformer')
        ->and($entry['stages'])->toBe([['stage' => PathsStage::class, 'values' => 1]])
        ->and($entry['field']['changedBy'])->toBe(SourceMap::OPERATION_TRANSFORMER)
        ->and($text)->toContain('Field summary (as built, before an operation transformer changed it):');
});

it('explains a component schema by its producer and source class', function (): void {
    $entry = explainJson('/components/schemas/AddressFixtureData/properties/street/type');

    expect($entry['exists'])->toBeTrue()
        ->and($entry['value'])->toBe('string')
        ->and($entry['stages'][0]['stage'])->toBe(ComponentsStage::class)
        ->and($entry['component']['key'])->toBe('AddressFixtureData')
        ->and($entry['component']['class'])->toBe(AddressFixtureData::class)
        ->and($entry['component']['producer'])->toBeString();
});

it('points from a response body at the component it references', function (): void {
    $result = explain('/paths/api/addresses/get/responses/200/content/application~1json/schema');

    expect($result['exit'])->toBe(0)
        ->and($result['output'])->toContain('References #/components/schemas/AddressFixtureData');
});

it('explains document metadata by the root stage', function (): void {
    $entry = explainJson('/info/title');

    expect($entry['stages'])->toBe([['stage' => RootStage::class, 'values' => 1]])
        ->and($entry['operation'])->toBeNull()
        ->and($entry['component'])->toBeNull();
});

it('summarises a container by the stages that wrote its values', function (): void {
    $result = explain('/paths/api/addresses/get');

    expect($result['exit'])->toBe(0)
        ->and($result['output'])
        ->toContain('value(s)')
        ->toContain('PathsStage')
        ->toContain('action: ' . ExplainAddressController::class . '::index');
});

it('fails on a pointer the document lacks and names the nearest existing node', function (): void {
    $result = explain('/paths/api/addresses/get/requestBody');

    expect($result['exit'])->toBe(1)
        ->and($result['output'])
        ->toContain('not in the document')
        ->toContain('nearest existing: /paths/~1api~1addresses/get')
        ->toContain('action: ' . ExplainAddressController::class . '::index');
});

it('fails on an unknown spec', function (): void {
    $result = explain('/info', ['--spec' => 'nope']);

    expect($result['exit'])->toBe(1)
        ->and($result['output'])->toContain("Spec 'nope' is not defined.");
});

it('leaves the recorder off for an ordinary generation', function (): void {
    app(OpenApiGenerationOrchestrator::class)->generateOne('default');

    expect(app(SourceMapRecorder::class)->recording)->toBeFalse()
        ->and(app(SourceMapRecorder::class)->build([], [])->explain('/info/title')->exists)->toBeFalse();
});

it('attributes every value of the document to exactly one stage', function (): void {
    $root = explainJson('');
    $document = generateSpec();

    $count = static function (array $node) use (&$count): int {
        if ($node === []) {
            return 1;
        }

        $total = 0;

        foreach ($node as $value) {
            $total += is_array($value) ? $count($value) : 1;
        }

        return $total;
    };

    $attributed = array_sum(array_column($root['stages'], 'values'));

    expect($root['values'])->toBe($attributed)
        ->and($attributed)->toBe($count($document));
});
