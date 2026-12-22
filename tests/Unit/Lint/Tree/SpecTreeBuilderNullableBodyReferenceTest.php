<?php

declare(strict_types=1);

use OpenApi\Annotations as OA;
use Radiergummi\OpenApi\Contracts\Lint\Rule;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintContext;
use Radiergummi\OpenApi\Lint\Rules\ResponseExampleMissing;
use Radiergummi\OpenApi\Lint\Rules\ResponseStatusUnconventional;
use Radiergummi\OpenApi\Lint\Tree\ApiNode;
use Radiergummi\OpenApi\Lint\Tree\OperationNode;
use Radiergummi\OpenApi\Lint\Tree\SpecTreeBuilder;
use Radiergummi\OpenApi\Lint\Tree\SpecTreeWalker;
use Radiergummi\OpenApi\Lint\TreeIndex;

uses()->group('openapi', 'lint');

/**
 * A document with a single POST operation whose request body and 200 response body are both the
 * given schema.
 */
function documentWithPostBodies(OA\Schema $schema): OA\OpenApi
{
    $operation = new OA\Post([
        'path' => '/things',
        'requestBody' => new OA\RequestBody([
            'description' => 'A thing.',
            'content' => [
                new OA\MediaType(['mediaType' => 'application/json', 'schema' => $schema]),
            ],
        ]),
        'responses' => [
            new OA\Response([
                'response' => 200,
                'description' => 'A thing.',
                'content' => [
                    new OA\MediaType(['mediaType' => 'application/json', 'schema' => $schema]),
                ],
            ]),
        ],
    ]);

    return new OA\OpenApi([
        'openapi' => '3.1.0',
        'info' => new OA\Info(['title' => 't', 'version' => '1']),
        'paths' => [new OA\PathItem(['path' => '/things', 'post' => $operation])],
    ]);
}

function nullableReferenceSchema(string $keyword = 'oneOf'): OA\Schema
{
    return new OA\Schema([
        $keyword => [
            new OA\Schema(['ref' => '#/components/schemas/Thing']),
            new OA\Schema(['type' => 'null']),
        ],
    ]);
}

/**
 * @param list<Rule> $rules
 *
 * @return list<Finding>
 */
function nullableBodyFindings(OA\OpenApi $document, array $rules): array
{
    $api = new SpecTreeBuilder()->build($document, []);
    $index = TreeIndex::build($api, $document, array_map(static fn(Rule $rule) => $rule->id, $rules), []);
    $context = new LintContext(api: $api, index: $index, rawSpec: $document, actionDescriptors: [], suppressions: []);

    return iterator_to_array(new SpecTreeWalker($rules)->walk($api, $context), preserve_keys: false);
}

function onlyOperation(ApiNode $api): OperationNode
{
    return $api->operations[0];
}

it('recovers the component reference of a nullable response body', function (string $keyword): void {
    $api = new SpecTreeBuilder()->build(documentWithPostBodies(nullableReferenceSchema($keyword)), []);

    expect(onlyOperation($api)->responses[0]->schemaRef)->toBe('Thing');
})->with(['oneOf', 'anyOf']);

it('recovers the component reference of a nullable request body', function (): void {
    $api = new SpecTreeBuilder()->build(documentWithPostBodies(nullableReferenceSchema()), []);

    expect(onlyOperation($api)->requestBody?->schemaRef)->toBe('Thing');
});

it('leaves a genuine union of references without a single component reference', function (): void {
    $schema = new OA\Schema([
        'oneOf' => [
            new OA\Schema(['ref' => '#/components/schemas/Thing']),
            new OA\Schema(['ref' => '#/components/schemas/Other']),
            new OA\Schema(['type' => 'null']),
        ],
    ]);

    $operation = onlyOperation(new SpecTreeBuilder()->build(documentWithPostBodies($schema), []));

    expect($operation->responses[0]->schemaRef)->toBeNull()
        ->and($operation->requestBody?->schemaRef)->toBeNull();
});

it('does not call a POST 200 with a nullable structured body unconventional', function (): void {
    $findings = nullableBodyFindings(
        documentWithPostBodies(nullableReferenceSchema()),
        [new ResponseStatusUnconventional()],
    );

    expect($findings)->toBe([]);
});

it('reports a missing example on a nullable structured response body', function (): void {
    $findings = nullableBodyFindings(
        documentWithPostBodies(nullableReferenceSchema()),
        [new ResponseExampleMissing()],
    );

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->ruleId)->toBe('response.example-missing');
});
