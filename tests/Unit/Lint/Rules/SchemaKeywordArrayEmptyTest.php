<?php

declare(strict_types=1);

use OpenApi\Annotations as OA;
use Radiergummi\OpenApi\Contracts\Lint\Severity;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintContext;
use Radiergummi\OpenApi\Lint\Rules\SchemaKeywordArrayEmpty;
use Radiergummi\OpenApi\Lint\Tree\SpecTreeBuilder;
use Radiergummi\OpenApi\Lint\Tree\SpecTreeWalker;
use Radiergummi\OpenApi\Lint\TreeIndex;
use Radiergummi\OpenApi\Tests\Support\OperationNodeFactory;

uses()->group('openapi', 'lint');

it('reports its id and level', function (): void {
    $rule = new SchemaKeywordArrayEmpty();

    expect($rule->id)
        ->toBe('schema.keyword-array-empty')
        ->and($rule->severity)->toBe(Severity::Broken);
});

it('emits a finding for a field schema with an empty keyword array', function (string $keyword): void {
    $raw = new OA\Property(['property' => 'status']);
    $raw->{$keyword} = [];

    $field = OperationNodeFactory::makeField(name: 'status', type: null, raw: $raw);

    $findings = iterator_to_array(
        new SchemaKeywordArrayEmpty()->checkField($field, OperationNodeFactory::emptyContext()),
    );

    expect($findings)
        ->toHaveCount(1)
        ->and($findings[0]->ruleId)->toBe('schema.keyword-array-empty')
        ->and($findings[0]->message)->toContain('Field "status"')->toContain("{$keyword}: []")
        ->and($findings[0]->location->jsonPointer)->toBe("properties/status/{$keyword}");
})->with(['type', 'oneOf', 'anyOf', 'allOf']);

it('emits a finding for a component schema with an empty keyword array', function (string $keyword): void {
    $raw = new OA\Schema([]);
    $raw->{$keyword} = [];

    $node = OperationNodeFactory::makeComponentSchema(name: 'Status', raw: $raw);

    $findings = iterator_to_array(
        new SchemaKeywordArrayEmpty()->checkComponentSchema($node, OperationNodeFactory::emptyContext()),
    );

    expect($findings)
        ->toHaveCount(1)
        ->and($findings[0]->message)->toContain('Component schema "Status"')->toContain("{$keyword}: []")
        ->and($findings[0]->location->jsonPointer)->toBe("#/components/schemas/Status/{$keyword}");
})->with(['type', 'oneOf', 'anyOf', 'allOf']);

it('emits one finding per empty keyword on the same schema', function (): void {
    $raw = new OA\Schema(['type' => [], 'oneOf' => []]);

    $node = OperationNodeFactory::makeComponentSchema(name: 'Status', raw: $raw);

    $findings = iterator_to_array(
        new SchemaKeywordArrayEmpty()->checkComponentSchema($node, OperationNodeFactory::emptyContext()),
    );

    expect($findings)->toHaveCount(2);
});

it('emits no finding for populated or absent keywords', function (): void {
    $rule = new SchemaKeywordArrayEmpty();
    $context = OperationNodeFactory::emptyContext();

    $populated = new OA\Property([
        'property' => 'status',
        'type' => ['string', 'null'],
        'oneOf' => [new OA\Schema(['type' => 'string'])],
    ]);

    expect(iterator_to_array($rule->checkField(
        OperationNodeFactory::makeField(name: 'status', raw: $populated),
        $context,
    )))->toBe([])
        ->and(iterator_to_array($rule->checkField(
            OperationNodeFactory::makeField(name: 'status', raw: new OA\Property(['property' => 'status'])),
            $context,
        )))->toBe([])
        ->and(iterator_to_array($rule->checkField(OperationNodeFactory::makeField(name: 'status'), $context)))->toBe([])
        ->and(iterator_to_array($rule->checkComponentSchema(
            OperationNodeFactory::makeComponentSchema(name: 'Status'),
            $context,
        )))->toBe([]);
});

it('leaves an empty enum to schema.enum-empty', function (): void {
    $raw = new OA\Schema([]);
    $raw->enum = [];

    $findings = iterator_to_array(new SchemaKeywordArrayEmpty()->checkComponentSchema(
        OperationNodeFactory::makeComponentSchema(name: 'Status', raw: $raw),
        OperationNodeFactory::emptyContext(),
    ));

    expect($findings)->toBe([]);
});

it('reaches a component schema and its properties through the tree walk', function (): void {
    $schema = new OA\Schema([
        'schema' => 'Thing',
        'type' => 'object',
        'allOf' => [],
        'properties' => [new OA\Property(['property' => 'kind', 'type' => []])],
    ]);

    $document = new OA\OpenApi([
        'openapi' => '3.1.0',
        'info' => new OA\Info(['title' => 't', 'version' => '1']),
        'paths' => [],
        'components' => new OA\Components(['schemas' => [$schema]]),
    ]);

    $rule = new SchemaKeywordArrayEmpty();
    $api = new SpecTreeBuilder()->build($document, []);
    $index = TreeIndex::build($api, $document, [$rule->id], []);
    $context = new LintContext(api: $api, index: $index, rawSpec: $document, actionDescriptors: [], suppressions: []);

    $pointers = array_map(
        static fn(Finding $finding): ?string => $finding->location->jsonPointer,
        iterator_to_array(new SpecTreeWalker([$rule])->walk($api, $context), preserve_keys: false),
    );

    expect($pointers)->toBe([
        '#/components/schemas/Thing/allOf',
        '#/components/schemas/Thing/properties/kind/type',
    ]);
});

it('is listed by openapi:lint --list', function (): void {
    $this->artisan('openapi:lint', ['--list' => true, '--format' => 'markdown'])
        ->expectsOutputToContain('| `schema.keyword-array-empty`')
        ->assertExitCode(0);
});
