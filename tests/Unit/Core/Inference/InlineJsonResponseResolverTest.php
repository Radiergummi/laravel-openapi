<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use OpenApi\Annotations as OA;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Radiergummi\OpenApi\Plugins\Core\Resolvers\InlineJsonResponseResolver;
use Radiergummi\OpenApi\Plugins\Core\Support\InlineJsonCallReader;
use Radiergummi\OpenApi\Plugins\Core\Support\SameClassResponseHelperReader;
use Radiergummi\OpenApi\Routing\ActionDescriptor;
use Radiergummi\OpenApi\Support\MethodBody\MethodBodyScanner;
use Radiergummi\OpenApi\Tests\Fixtures\InlineJsonFixtureController;
use Radiergummi\OpenApi\Tests\Fixtures\InlineJsonWithAttributeController;
use Radiergummi\OpenApi\Tests\Fixtures\SameClassHelperController;

uses()->group('openapi');

// region Helpers

function inlineJsonResolver(?LoggerInterface $logger = null): InlineJsonResponseResolver
{
    $scanner = new MethodBodyScanner();
    $callReader = new InlineJsonCallReader();

    return new InlineJsonResponseResolver(
        $scanner,
        $callReader,
        new SameClassResponseHelperReader($scanner, $callReader),
        $logger ?? new NullLogger(),
    );
}

/**
 * @param class-string $controller
 */
function inlineJsonActionDescriptor(
    string $method,
    string $controller = InlineJsonFixtureController::class,
): ActionDescriptor {
    return new ActionDescriptor(
        route: new Route(['GET'], '/test', static fn() => null),
        controller: new ReflectionClass($controller),
        method: new ReflectionMethod($controller, $method),
        summary: null,
        description: null,
    );
}

/**
 * Serialises the annotation the way the generator would, so assertions read the same array
 * shape the feature tests see in the emitted document.
 *
 * @return array<string, mixed>
 */
function inlineJsonSchema(OA\Response $response): array
{
    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized['content'])->toHaveKey('application/json');

    return $serialized['content']['application/json']['schema'];
}

// endregion

// region Literal bodies

it('builds an object schema with typed properties from a literal array', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('literalObject')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('200')
        ->and($response->description)->toBe('OK');

    $schema = inlineJsonSchema($response);

    expect($schema['type'])->toBe('object')
        ->and($schema['properties'])->toHaveKeys(['message', 'success', 'attempts', 'score'])
        ->and($schema['properties']['message']['type'])->toBe('string')
        ->and($schema['properties']['success']['type'])->toBe('boolean')
        ->and($schema['properties']['attempts']['type'])->toBe('integer')
        ->and($schema['properties']['score']['type'])->toBe('number');
});

it('recurses into nested literal arrays', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('nestedLiteral')));

    $schema = inlineJsonSchema($response);
    $nested = $schema['properties']['data'];

    expect($nested['type'])->toBe('object')
        ->and($nested['properties']['id']['type'])->toBe('integer')
        ->and($nested['properties']['tags']['type'])->toBe('array')
        ->and($nested['properties']['tags']['items']['type'])->toBe('string');
});

it('builds an array schema with typed items from a literal list', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('listOfScalars')));

    $schema = inlineJsonSchema($response);

    expect($schema['type'])->toBe('array')
        ->and($schema['items']['type'])->toBe('integer');
});

it('builds an array schema with object items from a literal list of objects', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('listOfObjects')));

    $schema = inlineJsonSchema($response);

    expect($schema['type'])->toBe('array')
        ->and($schema['items']['type'])->toBe('object')
        ->and($schema['items']['properties'])->toHaveKeys(['id', 'name']);
});

it('keeps a dynamic value under a literal key as an unconstrained property', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('partialLiteral')));

    $schema = inlineJsonSchema($response);

    expect($schema['properties'])->toHaveKeys(['logs', 'success'])
        // The dynamic value keeps its property, as an unconstrained (empty) schema.
        ->and($schema['properties']['logs'])->toBe([])
        ->and($schema['properties']['success']['type'])->toBe('boolean');
});

it('matches a json call wrapped in a further method chain', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('chainedCall')));

    expect(inlineJsonSchema($response)['properties'])->toHaveKey('cached');
});

it('refuses a json call chained into a body-mutating method and logs a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('setDataChain'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('setData');
});

it('reads a literal ->setStatusCode() over the json chain and keeps the body', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('setStatusCodeLiteral')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('201')
        ->and($response->description)->toBe('Created')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('created');
});

it('resolves a class-constant ->setStatusCode() over the json chain', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('setStatusCodeConstant')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('201')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('created');
});

it('refuses a non-literal ->setStatusCode() and logs a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('setStatusCodeDynamic'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('setStatusCode');
});

it('refuses a literal non-2xx ->setStatusCode() and logs a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('setStatusCodeNonSuccess'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('non-2xx')
        ->and($logger->records[0]['message'])->toContain('403');
});

it('documents a 204 from ->noContent() without a body schema', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('noContent')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('204')
        ->and($response->description)->toBe('No Content')
        ->and($logger->records)->toBeEmpty();

    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toHaveKey('content');
});

it('reads a literal status argument on ->noContent() and stays body-less', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('noContentExplicitStatus'),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('200')
        ->and($response->description)->toBe('OK')
        ->and($logger->records)->toBeEmpty();

    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toHaveKey('content');
});

it('reads a named status argument on ->noContent()', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('noContentNamedStatus'),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('202')
        ->and($response->description)->toBe('Accepted')
        ->and($logger->records)->toBeEmpty();
});

it('degrades a non-literal status argument on ->noContent() with a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('noContentDynamicStatus'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('response()->noContent()');
});

it('degrades a non-2xx literal status on ->noContent() with a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('noContentNonSuccess'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('404')
        ->and($logger->records[0]['message'])->toContain('response()->noContent()');
});

it('documents explicit sequential integer keys as a JSON array (AST path)', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('integerKeyedList')));

    $schema = inlineJsonSchema($response);

    expect($schema['type'])->toBe('array')
        ->and($schema['items']['type'])->toBe('string')
        ->and($schema)->not->toHaveKey('properties');
});

it('documents explicit sequential integer keys as a JSON array (evaluated class-constant path)', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('integerKeyedListConstant'),
    ));

    $schema = inlineJsonSchema($response);

    expect($schema['type'])->toBe('array')
        ->and($schema['items']['type'])->toBe('string')
        ->and($schema)->not->toHaveKey('properties');
});

it('prefers a returned json call over an earlier one only assigned to a variable', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('assignedThenReturned')));

    expect($response->response)->toBe('201')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('second');
});

// endregion

// region Status arguments

it('uses a literal status argument as the response status', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('literalStatus')));

    expect($response->response)->toBe('201')
        ->and($response->description)->toBe('Created');
});

it('resolves a class-constant status argument', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('classConstantStatus')));

    expect($response->response)->toBe('202')
        ->and($response->description)->toBe('Accepted');
});

it('reads named data and status arguments regardless of order', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('namedArguments')));

    expect($response->response)->toBe('201');

    $schema = inlineJsonSchema($response);

    expect($schema['properties'])->toHaveKey('queued')
        ->and($schema['properties']['queued']['type'])->toBe('boolean');
});

it('refuses the call and logs a note when the status argument is not literal', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('dynamicStatus')));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('status');
});

it('refuses a straight-line non-2xx literal so the success response is not evicted', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('guardedSuccessWithTerminalError'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('non-2xx')
        ->and($logger->records[0]['message'])->toContain('403');
});

it('refuses a nonsense literal status via the 2xx guard', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('nonsenseStatus')));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('999');
});

it('documents a 204 without a body schema', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('noContentStatus')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('204')
        ->and($response->description)->toBe('No Content')
        ->and($logger->records)->toBeEmpty();

    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toHaveKey('content');
});

it('documents a 205 without the readable body the call writes', function (): void {
    $result = inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('resetContentStatus'));
    $response = primaryResponseAnnotation($result);

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('205')
        ->and($response->description)->toBe('Reset Content')
        // The status is authored, so it must still defer the resource convention like any explicit one.
        ->and($result?->statusIsExplicit)->toBeTrue();

    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toHaveKey('content');
});

it('notes the discarded 205 body once, without advising an authoring attribute', function (): void {
    $logger = recordingLogger();

    inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('resetContentStatus'));

    expect($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain(InlineJsonFixtureController::class)
        ->and($logger->records[0]['message'])->toContain('resetContentStatus')
        ->and($logger->records[0]['message'])->toContain('205')
        // A response *is* inferred here, and advising #[Response] would invite re-authoring the very
        // body just dropped.
        ->and($logger->records[0]['message'])->not->toContain('no response inferred')
        ->and($logger->records[0]['message'])->not->toContain('#[Response]');
});

it('claims a 205 whose body it could not read, and notes the body the application still sends', function (
    string $action,
): void {
    $logger = recordingLogger();

    $result = inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor($action));
    $response = primaryResponseAnnotation($result);

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('205')
        ->and($result?->statusIsExplicit)->toBeTrue()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain($action)
        ->and($logger->records[0]['message'])->toContain('still sends')
        ->and($logger->records[0]['message'])->not->toContain('no response inferred');

    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toHaveKey('content');
})->with([
    'empty literal body' => ['emptyResetContent'],
    'unreadable variable body' => ['variableBodyResetContent'],
    'resource argument' => ['resourceResetContent'],
]);

it('keeps the untouched 204 path silent', function (): void {
    // The discarded-body note must not start firing on the gate this change does not move.
    $logger = recordingLogger();

    inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('noContentStatus'));

    expect($logger->records)->toBeEmpty();
});

it('keeps a content-bearing 2xx schema and stays silent', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(
        inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('literalStatus')),
    );

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('201')
        ->and(inlineJsonSchema($response)['type'])->toBe('object')
        ->and($logger->records)->toBeEmpty();
});

// endregion

// region Refused shapes

it('refuses a variable body and logs a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('variableBody')));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('#[Response]');
});

it('refuses a model expression body and logs a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('modelBody')));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1);
});

it('refuses the whole array when a key is dynamic', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('dynamicKey')));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1);
});

it('refuses a json call that only occurs in a conditional context and logs a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('conditionalOnly')));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('conditional');
});

// endregion

// region Silent skips

it('skips silently when json() has no data argument', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('emptyJson')));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('skips silently for an empty array literal', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('emptyArrayBody')));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('skips silently when no json call is present', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('noJsonCall')));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('skips silently when the json call sits beyond the statement limit', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(inlineJsonActionDescriptor('beyondStatementLimit')));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('never scans an action whose return type already carries schema information', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('typedReturnWithJsonBody'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('steps aside silently when the action carries a #[ResponseResource] authoring attribute', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('resourceAuthored', InlineJsonWithAttributeController::class),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('steps aside silently when the action carries a #[FractalResponse] authoring attribute', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('fractalAuthored', InlineJsonWithAttributeController::class),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

// endregion

// region OO JsonResponse construction

it('reads a new JsonResponse([...]) construction at parity with the helper form', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('constructedObject')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('200')
        ->and($response->description)->toBe('OK')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('constructed');
});

it('leaves a status-less construction non-explicit so the resource convention can still promote', function (): void {
    $result = inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('constructedObject'));

    expect($result)->not->toBeNull()
        ->and($result->statusIsExplicit)->toBeFalse();
});

it('marks a new JsonResponse([...], 201) explicit so it defers the resource convention', function (): void {
    $result = inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('constructedWithStatus'));

    expect($result)->not->toBeNull()
        ->and($result->statusIsExplicit)->toBeTrue()
        ->and($result->response->response)->toBe('201')
        ->and($result->response->description)->toBe('Created')
        ->and(inlineJsonSchema($result->response)['properties'])->toHaveKey('constructed');
});

it('matches a construction of an app subclass of Illuminate JsonResponse', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('constructedSubclass')));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('200')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('constructed');
});

it('reads named data and status arguments on a construction', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(inlineJsonActionDescriptor('constructedNamedArguments')));

    expect($response->response)->toBe('201')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('queued');
});

it('documents a 204 from new JsonResponse([], 204) without a body schema', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedNoContent'),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('204')
        ->and($response->description)->toBe('No Content')
        ->and($logger->records)->toBeEmpty();

    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    expect($serialized)->not->toHaveKey('content');
});

it('resolves a class-constant status (HTTP_NO_CONTENT) on a construction', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedNoContentConstant'),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('204')
        ->and($response->description)->toBe('No Content');
});

it('returns null for an argument-less new JsonResponse() (parity with the empty helper)', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedEmpty'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('degrades a non-literal status on a construction with a note', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedDynamicStatus'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('status');
});

it('steps aside on a non-2xx construction so it does not claim the primary response', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedNonSuccess'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('non-2xx')
        ->and($logger->records[0]['message'])->toContain('403');
});

it('ignores a construction of an unrelated class that merely shares the JsonResponse name', function (): void {
    $logger = recordingLogger();

    $response = primaryResponseAnnotation(inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedUnrelatedClass'),
    ));

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
});

it('prefers a returned construction over one only assigned to a variable', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('constructedAssignedThenReturned'),
    ));

    expect($response->response)->toBe('201')
        ->and(inlineJsonSchema($response)['properties'])->toHaveKey('second');
});

// endregion

// region Same-class status helper

/**
 * @return array<string, mixed>
 */
function sameClassHelperSerialized(OA\Response $response): array
{
    /** @var array<string, mixed> $serialized */
    $serialized = json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

    return $serialized;
}

it('reads a same-class $this->empty() helper as a contentless 204', function (): void {
    $logger = recordingLogger();

    $result = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('destroy', SameClassHelperController::class),
    );

    expect($result)->not->toBeNull()
        ->and($result->statusIsExplicit)->toBeTrue()
        ->and($result->response->response)->toBe('204')
        ->and($result->response->description)->toBe('No Content')
        ->and($logger->records)->toBeEmpty()
        ->and(sameClassHelperSerialized($result->response))->not->toHaveKey('content');
});

it('reads an explicit positional status argument on a same-class helper', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('reset', SameClassHelperController::class),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('205')
        ->and(sameClassHelperSerialized($response))->not->toHaveKey('content');
});

it('reads an explicit named status argument on a same-class helper', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('resetNamed', SameClassHelperController::class),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('205');
});

it('resolves a same-class helper whose body carries a whitelisted header chain', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('viaBodyChain', SameClassHelperController::class),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('204')
        ->and(sameClassHelperSerialized($response))->not->toHaveKey('content');
});

it('resolves a same-class helper returned through a whitelisted header chain at the call site', function (): void {
    $response = primaryResponseAnnotation(inlineJsonResolver()->resolvePrimaryResponse(
        inlineJsonActionDescriptor('destroyChainedHeaders', SameClassHelperController::class),
    ));

    expect($response)->not->toBeNull()
        ->and($response->response)->toBe('204');
});

it('resolves each per-construction body-less shape (make / new Response / noContent)', function (): void {
    $resolver = inlineJsonResolver();

    foreach (['viaMake', 'viaNewResponse', 'viaNoContent'] as $action) {
        $response = primaryResponseAnnotation($resolver->resolvePrimaryResponse(
            inlineJsonActionDescriptor($action, SameClassHelperController::class),
        ));

        expect($response)->not->toBeNull()
            ->and($response->response)->toBe('204')
            ->and(sameClassHelperSerialized($response))->not->toHaveKey('content');
    }
});

it('reads a factory-accessor helper (the motivating shape) as a contentless 204', function (string $action): void {
    $logger = recordingLogger();

    $result = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor($action, SameClassHelperController::class),
    );

    expect($result)->not->toBeNull()
        ->and($result->statusIsExplicit)->toBeTrue()
        ->and($result->response->response)->toBe('204')
        ->and($logger->records)->toBeEmpty()
        ->and(sameClassHelperSerialized($result->response))->not->toHaveKey('content');
})->with([
    'accessor method receiver' => 'viaFactory',
    'typed property receiver' => 'viaFactoryProperty',
]);

it('skips a factory-accessor helper that is body-bearing or on a non-factory receiver', function (string $action): void {
    // A factory make() carrying a body, and a ->make() on a non-factory receiver, are both
    // unrecognised body-less shapes: they fall through silently, never documenting a bogus 204.
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor($action, SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
})->with([
    'factory make() with a body' => 'viaFactoryMakeWithBody',
    'make() on a non-factory receiver' => 'viaNonFactoryMake',
]);

it('refuses a same-class helper with a non-readable status argument and logs a note', function (): void {
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('dynamicStatus', SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('$this->empty()');
});

it('refuses a same-class helper whose derived status is non-2xx', function (): void {
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('viaServerError', SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('non-2xx')
        ->and($logger->records[0]['message'])->toContain('500');
});

it('refuses a same-class helper longer than the statement window and logs one note', function (
    string $action,
    string $helper,
): void {
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor($action, SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain(sprintf('$this->%s()', $helper))
        ->and($logger->records[0]['message'])->toContain('longer than the 10 statements');
})->with([
    'a body-bearing return past the window' => ['viaLongTerminal', 'longTerminal'],
    'returns nested in a block past the window' => ['viaLongNestedSecondReturn', 'longNestedSecondReturn'],
    'a body-bearing return behind comment-only statements' => [
        'viaLongBehindCommentStatements',
        'longBehindCommentStatements',
    ],
    'a body-less early return' => ['viaLongEarlyReturn', 'longEarlyReturn'],
    'a body-less try/finally' => ['viaLongTryFinally', 'longTryFinally'],
]);

it('resolves a same-class helper whose whole body is inside the statement window', function (
    string $action,
): void {
    $logger = recordingLogger();

    $result = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor($action, SameClassHelperController::class),
    );

    expect($result)->not->toBeNull()
        ->and($result->statusIsExplicit)->toBeTrue()
        ->and($result->response->response)->toBe('204')
        ->and($logger->records)->toBeEmpty()
        ->and(sameClassHelperSerialized($result->response))->not->toHaveKey('content');
})->with([
    'ten statements' => 'viaWindowSizedTerminal',
    'ten statements and a trailing comment' => 'viaWindowSizedTrailingComment',
    'a statement holding more than ten nested ones' => 'viaWindowSizedNestedBlock',
]);

it('skips a long same-class method that is not a status helper silently', function (string $action): void {
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor($action, SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toBeEmpty();
})->with([
    'the only return past the window' => 'viaLongSingleReturn',
    'body-bearing' => 'viaLongBodyBearing',
    'two returns inside the window' => 'viaWindowSizedTwoReturns',
]);

it('refuses a same-class helper whose body is chained into a body-mutating call', function (): void {
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('viaBodyMutating', SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('body');
});

it('refuses a same-class helper chained into a body-mutating call at the call site', function (): void {
    $logger = recordingLogger();

    $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
        inlineJsonActionDescriptor('callSiteBodyMutating', SameClassHelperController::class),
    );

    expect($response)->toBeNull()
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['message'])->toContain('body');
});

it('refuses a same-class helper whose response is reached through a variable', function (): void {
    $logger = recordingLogger();

    // Both the ->setData() mutation case and the plain assignment case refuse: the gate keys on
    // directness, not on spotting the mutation the trace cannot see.
    foreach (['viaCached', 'viaAssignedNoContent'] as $action) {
        $logger = recordingLogger();

        $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
            inlineJsonActionDescriptor($action, SameClassHelperController::class),
        );

        expect($response)->toBeNull()
            ->and($logger->records)->toHaveCount(1)
            ->and($logger->records[0]['message'])->toContain('variable');
    }
});

it('refuses a same-class helper that delegates to another helper (no hop)', function (): void {
    $resolver = inlineJsonResolver();

    // Delegation reached through a variable, and delegation returned directly, both refuse.
    foreach (['viaAccepted', 'viaAcceptedDirect'] as $action) {
        $logger = recordingLogger();

        $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
            inlineJsonActionDescriptor($action, SameClassHelperController::class),
        );

        expect($response)->toBeNull()
            ->and($logger->records)->toHaveCount(1);
    }
});

it('skips a body-bearing same-class helper silently', function (): void {
    // A positional make(204) documents a body (arg 0 is content), and $this->ok() returns a
    // json() body: neither is a body-less status helper, so both fall through without a note.
    foreach (['viaPositionalMake', 'viaOk'] as $action) {
        $logger = recordingLogger();

        $response = inlineJsonResolver($logger)->resolvePrimaryResponse(
            inlineJsonActionDescriptor($action, SameClassHelperController::class),
        );

        expect($response)->toBeNull()
            ->and($logger->records)->toBeEmpty();
    }
});

// endregion
