<?php

declare(strict_types=1);

use Radiergummi\OpenApi\Support\Generator\Stages\ComponentsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\OverridesStage;
use Radiergummi\OpenApi\Support\Generator\Stages\PathsStage;
use Radiergummi\OpenApi\Support\Generator\Stages\RootStage;
use Radiergummi\OpenApi\Support\Provenance\FieldProvenance;
use Radiergummi\OpenApi\Support\Provenance\OperationOrigin;
use Radiergummi\OpenApi\Support\Provenance\SchemaProvenance;
use Radiergummi\OpenApi\Support\Provenance\SourceMap;
use Radiergummi\OpenApi\Support\Provenance\SourceMapArtifact;

uses()->group('openapi');

/**
 * A map of a document with one operation whose summary an override rewrote and whose description
 * was built and then removed, one recorded component and one nothing is known about.
 */
function artifactSourceMap(?string $file = '/srv/app/app/Http/UserController.php', ?string $route = 'users.index'): SourceMap
{
    $operation = '/paths/~1users/get';

    return new SourceMap(
        document: [
            'openapi' => '3.1.0',
            'info' => ['title' => 'Fixture'],
            'paths' => ['/users' => ['get' => [
                'summary' => 'From config',
                'responses' => ['200' => ['description' => 'OK']],
            ]]],
            'components' => ['schemas' => [
                'User' => ['type' => 'object'],
                'Harvested' => ['type' => 'string'],
            ]],
        ],
        leaves: [
            '/openapi' => '3.1.0',
            '/info/title' => 'Fixture',
            "{$operation}/summary" => 'From config',
            "{$operation}/responses/200/description" => 'OK',
            '/components/schemas/User/type' => 'object',
            '/components/schemas/Harvested/type' => 'string',
        ],
        writers: [
            '/openapi' => [RootStage::class],
            '/info/title' => [RootStage::class],
            "{$operation}/summary" => [PathsStage::class, OverridesStage::class],
            "{$operation}/responses/200/description" => [PathsStage::class],
            '/components/schemas/User/type' => [ComponentsStage::class],
            '/components/schemas/Harvested/type' => [ComponentsStage::class],
        ],
        removals: ["{$operation}/description" => OverridesStage::class],
        operations: [
            $operation => new OperationOrigin(
                action: 'App\\Http\\UserController::index',
                file: $file,
                line: 12,
                routeName: $route,
                fields: [
                    new FieldProvenance('summary', 'List users', 'convention', 'index'),
                    new FieldProvenance('description', 'All of them.', 'docblock', 'long description'),
                    new FieldProvenance('status', '200', 'convention', 'index → 200'),
                ],
            ),
            // Recorded while it was built, removed from the document since.
            '/paths/~1gone/get' => new OperationOrigin('App\\Gone::index', '/srv/app/Gone.php', 1, null, []),
        ],
        componentProvenance: ['User' => new SchemaProvenance(RootStage::class)],
        componentClasses: ['User' => FieldProvenance::class],
    );
}

function artifact(SourceMap $map, string $root = '/srv/app'): SourceMapArtifact
{
    return new SourceMapArtifact($map, 'public', 'openapi.yaml', $root);
}

it('lists each writing stage once and points every value at its last writer', function (): void {
    $map = artifact(artifactSourceMap())->toArray();

    expect($map['version'])->toBe(1)
        ->and($map['spec'])->toBe('public')
        ->and($map['document'])->toBe('openapi.yaml')
        ->and($map['stages'])->toBe([RootStage::class, OverridesStage::class, PathsStage::class, ComponentsStage::class])
        ->and($map['values'])->toBe([
            '/openapi' => 0,
            '/info/title' => 0,
            '/paths/~1users/get/summary' => 1,
            '/paths/~1users/get/responses/200/description' => 2,
            '/components/schemas/User/type' => 3,
            '/components/schemas/Harvested/type' => 3,
        ]);
});

it('describes the operations the document has, with every derived-field record', function (): void {
    $map = artifact(artifactSourceMap())->toArray();

    expect($map['operations'])->toBe([
        '/paths/~1users/get' => [
            'action' => 'App\\Http\\UserController::index',
            'file' => 'app/Http/UserController.php',
            'line' => 12,
            'route' => 'users.index',
            'fields' => [
                [
                    'field' => 'summary',
                    'value' => 'List users',
                    'source' => 'convention',
                    'reason' => 'index',
                    'supersededBy' => [],
                    'changedBy' => OverridesStage::class,
                ],
                [
                    'field' => 'description',
                    'value' => 'All of them.',
                    'source' => 'docblock',
                    'reason' => 'long description',
                    'supersededBy' => [],
                    'changedBy' => OverridesStage::class,
                ],
                [
                    'field' => 'status',
                    'value' => '200',
                    'source' => 'convention',
                    'reason' => 'index → 200',
                    'supersededBy' => [],
                    'changedBy' => null,
                ],
            ],
        ],
    ]);
});

it('describes every component schema of the document, with nulls where nothing was recorded', function (): void {
    expect(artifact(artifactSourceMap())->toArray()['components'])->toBe([
        'User' => [
            'key' => 'User',
            'class' => FieldProvenance::class,
            'producer' => RootStage::class,
            'degraded' => false,
            'reason' => null,
            'supersededBy' => [],
        ],
        'Harvested' => [
            'key' => 'Harvested',
            'class' => null,
            'producer' => null,
            'degraded' => null,
            'reason' => null,
            'supersededBy' => [],
        ],
    ]);
});

it('keys a component by its name as it is and its values by the escaped pointer', function (): void {
    $map = artifact(new SourceMap(
        document: ['components' => ['schemas' => [
            'Hand/Made~Schema' => ['type' => 'object'],
            // PHP turns a numeric name into an integer key.
            '123' => ['type' => 'string'],
            // Unescaped, the pointer of the second would be a node inside the first.
            'Pet' => ['type' => 'object'],
            'Pet/type' => ['type' => 'string'],
        ]]],
        leaves: [
            '/components/schemas/Hand~1Made~0Schema/type' => 'object',
            '/components/schemas/123/type' => 'string',
            '/components/schemas/Pet/type' => 'object',
            '/components/schemas/Pet~1type/type' => 'string',
        ],
        writers: [
            '/components/schemas/Hand~1Made~0Schema/type' => [ComponentsStage::class],
            '/components/schemas/123/type' => [ComponentsStage::class],
            '/components/schemas/Pet/type' => [ComponentsStage::class],
            '/components/schemas/Pet~1type/type' => [ComponentsStage::class],
        ],
        removals: [],
        operations: [],
        componentProvenance: [
            'Hand/Made~Schema' => new SchemaProvenance(RootStage::class),
            'Pet' => new SchemaProvenance(PathsStage::class),
        ],
        componentClasses: [],
    ));

    expect($map->toArray()['components'])->toBe([
        'Hand/Made~Schema' => [
            'key' => 'Hand/Made~Schema',
            'class' => null,
            'producer' => RootStage::class,
            'degraded' => false,
            'reason' => null,
            'supersededBy' => [],
        ],
        '123' => [
            'key' => '123',
            'class' => null,
            'producer' => null,
            'degraded' => null,
            'reason' => null,
            'supersededBy' => [],
        ],
        'Pet' => [
            'key' => 'Pet',
            'class' => null,
            'producer' => PathsStage::class,
            'degraded' => false,
            'reason' => null,
            'supersededBy' => [],
        ],
        'Pet/type' => [
            'key' => 'Pet/type',
            'class' => null,
            'producer' => null,
            'degraded' => null,
            'reason' => null,
            'supersededBy' => [],
        ],
    ])->and($map->toJson())
        ->toContain('"/components/schemas/Hand~1Made~0Schema/type": 0')
        ->toContain('"key": "123"');
});

it('writes a file path relative to the project root, with forward slashes', function (
    ?string $file,
    string $root,
    ?string $written,
): void {
    $operations = artifact(artifactSourceMap(file: $file), $root)->toArray()['operations'];

    expect($operations['/paths/~1users/get']['file'] ?? null)->toBe($written);
})->with([
    'below the root' => ['/srv/app/app/Http/A.php', '/srv/app', 'app/Http/A.php'],
    'root given with a trailing slash' => ['/srv/app/app/Http/A.php', '/srv/app/', 'app/Http/A.php'],
    'outside the root stays absolute' => ['/opt/package/src/A.php', '/srv/app', '/opt/package/src/A.php'],
    'a sibling directory sharing the prefix is outside' => ['/srv/app-old/A.php', '/srv/app', '/srv/app-old/A.php'],
    'Windows separators' => ['C:\\srv\\app\\app\\Http\\A.php', 'C:\\srv\\app', 'app/Http/A.php'],
    'Windows, outside the root' => ['D:\\vendor\\A.php', 'C:\\srv\\app', 'D:/vendor/A.php'],
    'no file' => [null, '/srv/app', null],
]);

it('writes null for a route name Laravel generated', function (?string $name, ?string $written): void {
    $operations = artifact(artifactSourceMap(route: $name))->toArray()['operations'];

    expect($operations['/paths/~1users/get']['route'] ?? null)->toBe($written);
})->with([
    'generated' => ['generated::Wq3mPz81XkLt0aYb', null],
    'named' => ['users.index', 'users.index'],
    'named like the prefix but not with it' => ['api.generated::x', 'api.generated::x'],
    'unnamed' => [null, null],
]);

it('writes empty maps as JSON objects and ends the file with one newline', function (): void {
    $json = artifact(new SourceMap([], [], [], [], [], [], []))->toJson();

    expect($json)->toBe(<<<'JSON'
        {
            "version": 1,
            "spec": "public",
            "document": "openapi.yaml",
            "stages": [],
            "values": {},
            "operations": {},
            "components": {}
        }

        JSON);
});

it('writes components as a JSON object even when the schema names read as list indexes', function (): void {
    // PHP makes `"0"` and `"1"` the integer keys 0 and 1, which is what a list has.
    $json = artifact(new SourceMap(
        document: ['components' => ['schemas' => ['0' => ['type' => 'object'], '1' => ['type' => 'string']]]],
        leaves: ['/components/schemas/0/type' => 'object', '/components/schemas/1/type' => 'string'],
        writers: [
            '/components/schemas/0/type' => [ComponentsStage::class],
            '/components/schemas/1/type' => [ComponentsStage::class],
        ],
        removals: [],
        operations: [],
        componentProvenance: [],
        componentClasses: [],
    ))->toJson();

    $components = json_decode($json, flags: JSON_THROW_ON_ERROR)->components;

    expect($components)->toBeObject()
        ->and(array_keys((array) $components))->toEqual(['0', '1'])
        ->and($components->{'1'}->key)->toBe('1');
});

it('leaves slashes and non-ASCII text unescaped', function (): void {
    expect(artifact(artifactSourceMap())->toJson())
        ->toContain('"/paths/~1users/get/summary": 1')
        ->toContain('"reason": "index → 200"')
        ->toContain('"file": "app/Http/UserController.php"');
});
