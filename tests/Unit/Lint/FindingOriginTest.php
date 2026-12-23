<?php

declare(strict_types=1);

use Radiergummi\OpenApi\Lint\FindingOrigin;
use Radiergummi\OpenApi\Support\Generator\Stages\ComponentsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\RootStage;
use Radiergummi\OpenApi\Support\Provenance\FieldProvenance;
use Radiergummi\OpenApi\Support\Provenance\OperationOrigin;
use Radiergummi\OpenApi\Support\Provenance\SchemaProvenance;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Support\Provenance\SourceMapEntry;
use Radiergummi\OpenApi\Tests\Support\FindingOriginFactory;

uses()->group('openapi', 'lint');

function originOperation(?string $action = 'App\\UserController::index'): OperationOrigin
{
    return new OperationOrigin(
        action: $action,
        file: 'app/UserController.php',
        line: 12,
        routeName: 'users.index',
        fields: [],
    );
}

it('has nothing to cite for an entry without operation, component record or stage', function (): void {
    expect(FindingOrigin::fromEntry(new SourceMapEntry(pointer: '/nowhere', exists: false)))->toBeNull()
        // The key is read off the pointer; without a record nothing says where the schema came from.
        ->and(FindingOrigin::fromEntry(new SourceMapEntry(
            pointer: '/components/schemas/Missing',
            exists: false,
            componentKey: 'Missing',
        )))->toBeNull();
});

it('describes every recorded part, coarse to fine', function (): void {
    $origin = FindingOriginFactory::staleSummary();

    expect($origin->lines())->toBe([
        'App\\Http\\UserController::index, app/Http/UserController.php:12',
        'summary from #[Summary] (method) (author override), as built, before OverridesStage changed it',
        'written by OverridesStage',
    ])->and($origin->toArray())->toBe([
        'pointer' => '/paths/~1users/get/summary',
        'stages' => [OverridesStage::class],
        'operation' => [
            'action' => 'App\\Http\\UserController::index',
            'file' => 'app/Http/UserController.php',
            'line' => 12,
            'route' => 'users.index',
        ],
        'field' => [
            'field' => 'summary',
            'value' => 'List users',
            'source' => '#[Summary] (method)',
            'reason' => 'author override',
            'supersededBy' => [],
            'changedBy' => OverridesStage::class,
        ],
        'component' => null,
    ]);
});

it('names an operation transformer as the changer in its own words', function (): void {
    $origin = FindingOrigin::fromEntry(new SourceMapEntry(
        pointer: '/paths/~1users/get/summary',
        exists: true,
        stages: [PathsStage::class => 1],
        operation: originOperation(),
        field: new FieldProvenance('summary', 'List users', 'convention', 'index'),
        fieldChangedBy: SourceMap::OPERATION_TRANSFORMER,
    ));

    expect($origin?->lines()[1])
        ->toBe('summary from convention (index), as built, before an operation transformer changed it');
});

it('cites the operation alone when asked to, dropping field, component and stage', function (): void {
    $origin = FindingOrigin::fromEntry(
        new SourceMapEntry(
            pointer: '/paths/~1users/get',
            exists: true,
            stages: [PathsStage::class => 9, OverridesStage::class => 1],
            operation: originOperation(),
        ),
        operationOnly: true,
    );

    expect($origin?->lines())->toBe(['App\\UserController::index, app/UserController.php:12'])
        ->and($origin?->toArray())->toMatchArray(['stages' => [], 'field' => null, 'component' => null]);
});

it('drops the field record and the stage of a value the document does not have', function (): void {
    $origin = FindingOrigin::fromEntry(new SourceMapEntry(
        pointer: '/paths/~1users/get/summary',
        exists: false,
        operation: originOperation(),
        field: new FieldProvenance('summary', 'List users', 'convention', 'index'),
        fieldChangedBy: OverridesStage::class,
    ));

    expect($origin?->lines())->toBe(['App\\UserController::index, app/UserController.php:12'])
        ->and($origin?->toArray()['field'])->toBeNull();
});

it('describes a closure action without a class name', function (): void {
    $origin = FindingOrigin::fromEntry(new SourceMapEntry(
        pointer: '/paths/~1users/get',
        exists: true,
        operation: originOperation(action: null),
    ));

    expect($origin?->lines())->toBe(['closure, app/UserController.php:12']);
});

it('describes a component schema with what was recorded about it', function (
    ?string $class,
    ?SchemaProvenance $provenance,
    string $line,
): void {
    assert($class === null || class_exists($class));

    $origin = FindingOrigin::fromEntry(new SourceMapEntry(
        pointer: '/components/schemas/User/properties/name',
        exists: true,
        stages: [ComponentsStage::class => 1],
        componentKey: 'User',
        componentClass: $class,
        component: $provenance,
    ));

    expect($origin?->lines())->toBe([$line, 'written by ComponentsStage'])
        ->and($origin?->toArray()['component'])->toMatchArray(['key' => 'User', 'class' => $class]);
})->with([
    'class and producer' => [
        FieldProvenance::class,
        new SchemaProvenance(RootStage::class),
        'schema User built from ' . FieldProvenance::class . ' by RootStage',
    ],
    'degraded producer' => [
        FieldProvenance::class,
        new SchemaProvenance(RootStage::class, degraded: true, reason: 'unreadable cast'),
        'schema User built from ' . FieldProvenance::class . ' by RootStage (degraded: unreadable cast)',
    ],
    'degraded without a reason' => [
        null,
        new SchemaProvenance(RootStage::class, degraded: true),
        'schema User by RootStage (degraded)',
    ],
    'class only' => [FieldProvenance::class, null, 'schema User built from ' . FieldProvenance::class],
]);

it('cites the stage but no schema for a component the map has no record of', function (): void {
    $origin = FindingOrigin::fromEntry(new SourceMapEntry(
        pointer: '/components/schemas/Harvested',
        exists: true,
        stages: [ComponentsStage::class => 3],
        componentKey: 'Harvested',
    ));

    expect($origin?->lines())->toBe(['written by ComponentsStage'])
        ->and($origin?->toArray()['component'])->toBeNull();
});

it('lists every stage that last wrote a value under the pointer', function (): void {
    $origin = FindingOrigin::fromEntry(new SourceMapEntry(
        pointer: '/info',
        exists: true,
        stages: [RootStage::class => 3, OverridesStage::class => 1],
    ));

    expect($origin?->lines())->toBe(['written by RootStage, OverridesStage']);
});
