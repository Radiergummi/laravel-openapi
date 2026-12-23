<?php

declare(strict_types=1);

use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\RootStage;
use Radiergummi\OpenApi\Support\Generator\Stages\TransformersStage;
use Radiergummi\OpenApi\Support\Provenance\FieldProvenance;
use Radiergummi\OpenApi\Support\Provenance\OperationOrigin;
use Radiergummi\OpenApi\Support\Provenance\SchemaProvenance;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Support\Provenance\SourceMapRecorder;

uses()->group('openapi');

function sourceMapDocument(): OA\OpenApi
{
    return new OA\OpenApi([
        'openapi' => '3.1.0',
        'info' => new OA\Info(['title' => 'API', 'version' => '1.0.0']),
    ]);
}

function sourceMapOperation(string $summary): OA\PathItem
{
    return new OA\PathItem([
        'path' => '/api/users',
        'get' => new OA\Get([
            'summary' => $summary,
            'responses' => [new OA\Response(['response' => '200', 'description' => 'OK'])],
        ]),
    ]);
}

function sourceMapOrigin(): OperationOrigin
{
    return new OperationOrigin(
        action: 'App\Http\Controllers\UserController::index',
        file: '/app/Http/Controllers/UserController.php',
        line: 12,
        routeName: 'users.index',
        fields: [
            new FieldProvenance('summary', 'List users', 'convention', 'index → List'),
            new FieldProvenance('status', '200', 'default', 'no explicit status'),
        ],
    );
}

/**
 * Runs three stages by hand: the root, an operation, then a rewrite of its summary.
 */
function recordedSourceMap(): SourceMap
{
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $recorder->recordStage(RootStage::class, $document);

    $document->paths = [sourceMapOperation('List users')];
    $recorder->recordStage(PathsStage::class, $document);
    $recorder->recordOperation('/paths/~1api~1users/get', sourceMapOrigin(), $document->paths[0]->get);

    $document->paths = [sourceMapOperation('Summary from config')];
    $recorder->recordStage(OverridesStage::class, $document);

    return $recorder->build(
        ['User' => new SchemaProvenance(producer: SourceMapRecorder::class, reason: 'from a class')],
        ['User' => stdClass::class],
    );
}

it('records nothing until it is enabled', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->recordStage(RootStage::class, sourceMapDocument());
    $recorder->recordOperation(
        '/paths/~1api~1users/get',
        new OperationOrigin(null, null, null, null, []),
        new OA\Get([]),
    );

    $entry = $recorder->build([], [])->explain('/info/title');

    expect($recorder->recording)->toBeFalse()
        ->and($entry->exists)->toBeFalse();
});

it('attributes a value to the stage that wrote it', function (): void {
    $entry = recordedSourceMap()->explain('/info/title');

    expect($entry->exists)->toBeTrue()
        ->and($entry->value)->toBe('API')
        ->and($entry->stages)->toBe([RootStage::class => 1])
        ->and($entry->earlierStages)->toBe([])
        ->and($entry->operation)->toBeNull();
});

it('attributes a rewritten value to the last stage and keeps the earlier one', function (): void {
    $entry = recordedSourceMap()->explain('/paths/api/users/get/summary');

    expect($entry->pointer)->toBe('/paths/~1api~1users/get/summary')
        ->and($entry->value)->toBe('Summary from config')
        ->and($entry->stages)->toBe([OverridesStage::class => 1])
        ->and($entry->earlierStages)->toBe([PathsStage::class]);
});

it('flags a field record that a later stage has overtaken', function (): void {
    $entry = recordedSourceMap()->explain('/paths/api/users/get/summary');

    expect($entry->field?->source)->toBe('convention')
        ->and($entry->fieldChangedBy)->toBe(OverridesStage::class);
});

it('flags a field record that one of the operation\'s own transformers overtook', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;

    $recorder->recordOperation('/paths/~1api~1users/get', sourceMapOrigin(), $operation);
    $operation->summary = 'Summary from a transformer';
    $recorder->recordTransformedOperation('/paths/~1api~1users/get', $operation);
    $recorder->recordStage(PathsStage::class, $document);

    $map = $recorder->build([], []);
    $summary = $map->explain('/paths/api/users/get/summary');
    $status = $map->explain('/paths/api/users/get/responses/200');

    expect($summary->stages)->toBe([PathsStage::class => 1])
        ->and($summary->field?->source)->toBe('convention')
        ->and($summary->fieldChangedBy)->toBe(SourceMap::OPERATION_TRANSFORMER)
        ->and($status->field?->field)->toBe('status')
        ->and($status->fieldChangedBy)->toBeNull();
});

it('flags a list field a later stage only shortened', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;
    $operation->tags = ['Users', 'Internal'];

    $recorder->recordOperation('/paths/~1api~1users/get', new OperationOrigin(
        action: null,
        file: null,
        line: null,
        routeName: null,
        fields: [new FieldProvenance('tags', 'Users, Internal', 'convention', 'from the controller')],
    ), $operation);
    $recorder->recordStage(PathsStage::class, $document);

    $operation->tags = ['Users'];
    $recorder->recordStage(OverridesStage::class, $document);

    $map = $recorder->build([], []);

    // The surviving element was never rewritten, so only the removal beside it gives this away.
    expect($map->explain('/paths/api/users/get/tags')->stages)->toBe([PathsStage::class => 1])
        ->and($map->explain('/paths/api/users/get/tags')->fieldChangedBy)->toBe(OverridesStage::class)
        ->and($map->explain('/paths/api/users/get/tags/0')->fieldChangedBy)->toBe(OverridesStage::class);
});

it('judges staleness on the whole field when one element of it is asked about', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;
    $operation->tags = ['Users', 'Internal'];

    $recorder->recordOperation('/paths/~1api~1users/get', new OperationOrigin(
        action: null,
        file: null,
        line: null,
        routeName: null,
        fields: [new FieldProvenance('tags', 'Users, Internal', 'convention', 'from the controller')],
    ), $operation);
    $recorder->recordStage(PathsStage::class, $document);

    $operation->tags = ['Users', 'Public'];
    $recorder->recordStage(OverridesStage::class, $document);

    $untouched = $recorder->build([], [])->explain('/paths/api/users/get/tags/0');

    expect($untouched->stages)->toBe([PathsStage::class => 1])
        ->and($untouched->fieldChangedBy)->toBe(OverridesStage::class);
});

it('flags the record of a field an operation transformer removed', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;

    $recorder->recordOperation('/paths/~1api~1users/get', sourceMapOrigin(), $operation);
    $operation->summary = Generator::UNDEFINED;
    $recorder->recordTransformedOperation('/paths/~1api~1users/get', $operation);
    $recorder->recordStage(PathsStage::class, $document);

    $entry = $recorder->build([], [])->explain('/paths/api/users/get/summary');

    expect($entry->exists)->toBeFalse()
        ->and($entry->field?->source)->toBe('convention')
        ->and($entry->fieldChangedBy)->toBe(SourceMap::OPERATION_TRANSFORMER);
});

it('flags the record of a field a later stage removed', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;

    $recorder->recordOperation('/paths/~1api~1users/get', sourceMapOrigin(), $operation);
    $recorder->recordTransformedOperation('/paths/~1api~1users/get', $operation);
    $recorder->recordStage(PathsStage::class, $document);

    $operation->summary = Generator::UNDEFINED;
    $recorder->recordStage(TransformersStage::class, $document);

    $entry = $recorder->build([], [])->explain('/paths/api/users/get/summary');

    expect($entry->exists)->toBeFalse()
        ->and($entry->removedBy)->toBe(TransformersStage::class)
        ->and($entry->field?->source)->toBe('convention')
        ->and($entry->fieldChangedBy)->toBe(TransformersStage::class);
});

it('does not flag a field a transformer left alone', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;

    $recorder->recordOperation('/paths/~1api~1users/get', sourceMapOrigin(), $operation);
    $recorder->recordTransformedOperation('/paths/~1api~1users/get', $operation);
    $recorder->recordStage(PathsStage::class, $document);

    expect($recorder->build([], [])->explain('/paths/api/users/get/summary')->fieldChangedBy)->toBeNull();
});

it('leaves a value an unchanged stage passed over with its original writer', function (): void {
    $entry = recordedSourceMap()->explain('/paths/api/users/get/responses/200/description');

    expect($entry->stages)->toBe([PathsStage::class => 1])
        ->and($entry->earlierStages)->toBe([])
        ->and($entry->field?->field)->toBe('status')
        ->and($entry->fieldChangedBy)->toBeNull();
});

it('explains the status record only on the response it names', function (): void {
    $map = recordedSourceMap();

    expect($map->explain('/paths/api/users/get/responses/200')->field?->field)->toBe('status')
        ->and($map->explain('/paths/api/users/get/responses/404')->field)->toBeNull();
});

it('counts the values below a container by their last writer', function (): void {
    $entry = recordedSourceMap()->explain('/paths/api/users/get');

    expect($entry->value)->toBeNull()
        ->and($entry->leafCount)->toBe(2)
        ->and($entry->stages)->toBe([OverridesStage::class => 1, PathsStage::class => 1])
        ->and($entry->operation?->action)->toBe('App\Http\Controllers\UserController::index')
        ->and($entry->operation?->line)->toBe(12)
        ->and($entry->field)->toBeNull();
});

it('names the stage that removed a value an earlier stage wrote', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $recorder->recordStage(PathsStage::class, $document);

    $document->paths = [];
    $recorder->recordStage(TransformersStage::class, $document);

    $entry = $recorder->build([], [])->explain('/paths/api/users/get/summary');

    expect($entry->exists)->toBeFalse()
        ->and($entry->removedBy)->toBe(TransformersStage::class);
});

it('still finds the operation behind a plain-slash pointer once its whole path item is gone', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $operation = $document->paths[0]->get;

    $recorder->recordOperation('/paths/~1api~1users/get', sourceMapOrigin(), $operation);
    $recorder->recordTransformedOperation('/paths/~1api~1users/get', $operation);
    $recorder->recordStage(PathsStage::class, $document);

    $document->paths = [];
    $recorder->recordStage(TransformersStage::class, $document);

    $map = $recorder->build([], []);
    $plain = $map->explain('/paths/api/users/get/summary');
    $escaped = $map->explain('/paths/~1api~1users/get/summary');
    $pathItem = $map->explain('/paths/api/users');

    expect($plain->pointer)->toBe('/paths/~1api~1users/get/summary')
        ->and($plain->exists)->toBeFalse()
        ->and($plain->removedBy)->toBe(TransformersStage::class)
        ->and($plain->operation?->routeName)->toBe('users.index')
        ->and($plain->field?->source)->toBe('convention')
        ->and($plain->fieldChangedBy)->toBe(TransformersStage::class)
        ->and($plain)->toEqual($escaped)
        ->and($pathItem->pointer)->toBe('/paths/~1api~1users')
        ->and($pathItem->removedBy)->toBe(TransformersStage::class);
});

it('reports the nearest existing ancestor of an absent pointer', function (): void {
    $entry = recordedSourceMap()->explain('/paths/api/users/get/requestBody/content');

    expect($entry->exists)->toBeFalse()
        ->and($entry->removedBy)->toBeNull()
        ->and($entry->nearestPointer)->toBe('/paths/~1api~1users/get')
        ->and($entry->pointer)->toBe('/paths/~1api~1users/get/requestBody/content')
        ->and($entry->operation?->routeName)->toBe('users.index');
});

it('forgets a removal once a later stage writes the value again', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->paths = [sourceMapOperation('List users')];
    $recorder->recordStage(PathsStage::class, $document);

    $document->paths = [];
    $recorder->recordStage(OverridesStage::class, $document);

    $document->paths = [sourceMapOperation('List users')];
    $recorder->recordStage(TransformersStage::class, $document);

    $entry = $recorder->build([], [])->explain('/paths/api/users/get/summary');

    expect($entry->exists)->toBeTrue()
        ->and($entry->removedBy)->toBeNull()
        ->and($entry->stages)->toBe([TransformersStage::class => 1])
        ->and($entry->earlierStages)->toBe([PathsStage::class]);
});

it('joins a component pointer with the registry provenance and its class', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->components = new OA\Components([
        'schemas' => [new OA\Schema(['schema' => 'User', 'type' => 'object'])],
    ]);
    $recorder->recordStage(RootStage::class, $document);

    $entry = $recorder
        ->build(['User' => new SchemaProvenance(producer: SourceMapRecorder::class)], ['User' => stdClass::class])
        ->explain('#/components/schemas/User/type');

    expect($entry->componentKey)->toBe('User')
        ->and($entry->componentClass)->toBe(stdClass::class)
        ->and($entry->component?->producer)->toBe(SourceMapRecorder::class)
        ->and($entry->value)->toBe('object');
});

it('points at the target when the path runs through a reference', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->components = new OA\Components([
        'schemas' => [new OA\Schema([
            'schema' => 'Team',
            'type' => 'object',
            'properties' => [new OA\Property(['property' => 'owner', 'ref' => '#/components/schemas/User'])],
        ])],
    ]);
    $recorder->recordStage(RootStage::class, $document);
    $map = $recorder->build([], []);

    expect($map->explain('/components/schemas/Team/properties/owner')->reference)
        ->toBe('#/components/schemas/User')
        ->and($map->explain('/components/schemas/Team/properties/owner/properties/name')->reference)
        ->toBe('#/components/schemas/User')
        ->and($map->explain('/components/schemas/Team/type')->reference)->toBeNull();
});

it('treats an empty container as a value of its own', function (): void {
    $recorder = new SourceMapRecorder();
    $recorder->enable();

    $document = sourceMapDocument();
    $document->components = new OA\Components([
        'schemas' => [new OA\Schema(['schema' => 'Empty', 'type' => 'object', 'required' => []])],
    ]);
    $recorder->recordStage(RootStage::class, $document);

    $entry = $recorder->build([], [])->explain('/components/schemas/Empty/required');

    expect($entry->exists)->toBeTrue()
        ->and($entry->stages)->toBe([RootStage::class => 1]);
});
