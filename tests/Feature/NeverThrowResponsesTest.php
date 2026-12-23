<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintOptions;
use Radiergummi\OpenApi\Lint\LintRunner;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\GoneFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\InheritedVariableStatusFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\ShortNameFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\StatusArgumentFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrowFixtureController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function json_encode;
use function ltrim;
use function sort;
use function str_contains;

uses()->group('openapi');

const NEVER_THROW_NOTE = 'its error response was not derived from the throw';

beforeEach(function (): void {
    config()->set('openapi.exception_responses', [
        ...config('openapi.exception_responses'),
        // A key written as a short name, and a class mapped although its status is an argument.
        'ShortNameFixtureException' => ['status' => 402, 'description' => 'Payment required'],
        StatusArgumentFixtureException::class => ['status' => 400, 'description' => 'Bad request'],
        InheritedVariableStatusFixtureException::class => ['status' => 400, 'description' => 'Bad request'],
    ]);
    app()->forgetScopedInstances();

    $this->logger = recordingLogger();
    app()->instance(LoggerInterface::class, $this->logger);
});

/**
 * Generates the spec for one fixture action and returns its response keys, sorted.
 *
 * @return list<string>
 */
function neverThrowResponseKeys(string $action): array
{
    Route::get("/never/{$action}", [NeverThrowFixtureController::class, $action]);

    $keys = array_map(strval(...), array_keys(generateSpec()['paths']["/never/{$action}"]['get']['responses']));
    sort($keys);

    return $keys;
}

/**
 * @return list<string>
 */
function neverThrowNotes(object $logger): array
{
    return array_values(array_map(
        static fn(array $record): string => $record['message'],
        array_filter(
            $logger->records,
            static fn(array $record): bool => str_contains($record['message'], NEVER_THROW_NOTE),
        ),
    ));
}

// region Matched

it('documents the mapped status of a lone throw in a never action', function (string $action, string $status): void {
    expect(neverThrowResponseKeys($action))->toBe([$status, 'default'])
        ->and(neverThrowNotes($this->logger))->toBe([]);
})->with([
    'a mapped framework exception' => ['mapped', '404'],
    'parentheses around the new' => ['parenthesised', '409'],
    '#[ExceptionResponse] on the class' => ['attributed', '410'],
    'an HTTP exception with a constructor of its own' => ['fixedStatus', '402'],
    'a translated message to a constructor of its own' => ['fixedStatusWithMessage', '402'],
    'the exception code and headers of a framework exception' => ['frameworkWithCode', '404'],
    'the untyped arguments of a Laravel exception' => ['laravelWithUntypedArguments', '429'],
    'a class that can take a status, given none' => ['variableStatusDefault', '400'],
    'a class that can take a status, given a message' => ['variableStatusMessageOnly', '400'],
    'a class that can take a status, given a named message' => ['variableStatusNamedMessage', '400'],
    'an exception code to the constructor of PHP itself' => ['interfaceBuiltByPhp', '409'],
    'an imported alias' => ['aliased', '404'],
    'a namespace-relative name' => ['namespaceRelative', '410'],
    'a comment after the throw, on its line' => ['trailingComment', '404'],
    'a comment after the throw, on a line of its own' => ['trailingCommentLine', '404'],
    'a comment before the throw' => ['leadingComment', '404'],
    'a validation exception built from the validator alone' => ['validationWithValidator', '422'],
    'an action declared in a trait of another namespace' => ['fromTrait', '409'],
]);

it('documents the mapped status even when an argument never returns, a stated limit', function (): void {
    // `new NotFoundHttpException(abort(403))`: the 403 is what is served, and the abort reader
    // documents it; the 404 beside it cannot occur.
    expect(neverThrowResponseKeys('neverReturningArgument'))->toBe(['403', '404', 'default']);
});

it('uses the mapping entry as it stands, kept on the operation', function (): void {
    Route::get('/never/mapped', [NeverThrowFixtureController::class, 'mapped']);
    Route::get('/never/attributed', [NeverThrowFixtureController::class, 'attributed']);

    $spec = generateSpec();

    expect($spec['paths']['/never/mapped']['get']['responses']['404'])
        ->toBe(['description' => 'Not found'])
        ->and($spec['paths']['/never/mapped']['get']['responses']['default']['description'])
        ->toBe('The action never returns a successful response.')
        ->and($spec['paths']['/never/attributed']['get']['responses']['410']['description'])
        ->toBe('The resource is gone for good.');
});

it('adds nothing to a throw the action already declares', function (): void {
    Route::get('/never/declaredToo', [NeverThrowFixtureController::class, 'declaredToo']);
    Route::get('/never/mapped', [NeverThrowFixtureController::class, 'mapped']);

    $spec = generateSpec();
    $declared = $spec['paths']['/never/declaredToo']['get']['responses'];

    // The declared throw is documented as it always was: through the shared component.
    expect($declared['404'])->toBe(['$ref' => '#/components/responses/NotFound'])
        ->and($spec['components']['responses']['NotFound'])->toBe(['description' => 'Not found'])
        ->and(array_keys($declared))->toEqualCanonicalizing(['404', 'default'])
        ->and(neverThrowNotes($this->logger))->toBe([]);
});

it('adds the status of the throw beside the declared ones', function (): void {
    Route::get('/never/declaredOther', [NeverThrowFixtureController::class, 'declaredOther']);

    $spec = generateSpec();
    $responses = $spec['paths']['/never/declaredOther']['get']['responses'];

    expect(array_map(strval(...), array_keys($responses)))->toEqualCanonicalizing(['404', '409', 'default'])
        ->and($responses['409'])->toBe(['$ref' => '#/components/responses/Conflict'])
        ->and($responses['404'])->toBe(['description' => 'Not found']);
});

it('leaves a declared response for the same status as declared', function (): void {
    Route::get('/never/declaredSameStatus', [NeverThrowFixtureController::class, 'declaredSameStatus']);
    Route::get('/never/missing', [NeverThrowFixtureController::class, 'missing']);

    $spec = generateSpec();

    expect($spec['paths']['/never/declaredSameStatus']['get']['responses']['404'])
        ->toBe(['$ref' => '#/components/responses/NotFound'])
        ->and($spec['components']['responses']['NotFound'])->toBe(['description' => 'Not found'])
        // Alone, the same throw does supply the 404.
        ->and($spec['paths']['/never/missing']['get']['responses']['404'])
        ->toBe(['description' => 'Missing, says the throw.']);
});

it('reads the attribute on the thrown class before the config entry', function (): void {
    config()->set('openapi.exception_responses', [
        ...config('openapi.exception_responses'),
        GoneFixtureException::class => ['status' => 409, 'description' => 'Conflict, says the config.'],
    ]);
    app()->forgetScopedInstances();

    expect(neverThrowResponseKeys('attributed'))->toBe(['410', 'default']);
});

it('still maps a declared throw by its short name', function (): void {
    expect(neverThrowResponseKeys('declaredShortName'))->toBe(['402', 'default'])
        ->and(neverThrowNotes($this->logger))->toBe([]);
});

it('lets an authored response for the status win', function (): void {
    Route::get('/never/explicitResponse', [NeverThrowFixtureController::class, 'explicitResponse']);

    $responses = generateSpec()['paths']['/never/explicitResponse']['get']['responses'];

    expect(array_keys($responses))->toEqualCanonicalizing(['404', 'default'])
        ->and($responses['404']['description'])->toBe('Authored not found.');
});

// endregion

// region Yields to what is already documented

/**
 * Registers the two `never` actions whose status something else documents, and their ordinary
 * counterparts, in the given order.
 */
function registerNeverThrowCollisions(bool $neverFirst): void
{
    $never = static function (): void {
        Route::post('/never/afterFormRequest', [NeverThrowFixtureController::class, 'afterFormRequest']);
        Route::get('/never/afterBinding/{article}', [NeverThrowFixtureController::class, 'afterBinding']);
        Route::get('/never/mapped', [NeverThrowFixtureController::class, 'mapped']);
    };
    $ordinary = static function (): void {
        Route::post('/ordinary/form', [NeverThrowFixtureController::class, 'ordinaryForm']);
        Route::get('/ordinary/binding/{article}', [NeverThrowFixtureController::class, 'ordinaryBinding']);
    };

    $neverFirst ? $never() : $ordinary();
    $neverFirst ? $ordinary() : $never();
}

it('leaves the validation response of a form request as it was', function (string $envelope): void {
    config()->set('openapi.error_envelope', $envelope);
    app()->forgetScopedInstances();
    registerNeverThrowCollisions(neverFirst: true);

    $paths = generateSpec()['paths'];
    $never = $paths['/never/afterFormRequest']['post']['responses'];

    // The form request answers 422 before the throw is reached, in its own shape.
    expect($never['422'])->toBe($paths['/ordinary/form']['post']['responses']['422'])
        ->and(json_encode($never['422']))->not->toContain('Unprocessable entity')
        ->and(array_map(strval(...), array_keys($never)))->toEqualCanonicalizing(['422', 'default']);
})->with(['none', 'laravel', 'rfc7807']);

it('leaves the not-found response of a route binding as it was', function (string $envelope): void {
    config()->set('openapi.error_envelope', $envelope);
    app()->forgetScopedInstances();
    registerNeverThrowCollisions(neverFirst: true);

    $paths = generateSpec()['paths'];
    $never = $paths['/never/afterBinding/{article}']['get']['responses'];

    expect($never['404'])->toBe($paths['/ordinary/binding/{article}']['get']['responses']['404'])
        ->and(array_map(strval(...), array_keys($never)))->toEqualCanonicalizing(['404', 'default']);
})->with(['none', 'laravel', 'rfc7807']);

it('never writes the shared response of a status, whichever route comes first', function (bool $neverFirst): void {
    registerNeverThrowCollisions($neverFirst);

    $spec = generateSpec();

    expect($spec['components']['responses'])->toEqual([
        'NotFound' => ['description' => 'Resource not found'],
        'ValidationFailed' => ['description' => 'Validation failed'],
    ])
        ->and($spec['paths']['/never/afterFormRequest']['post']['responses']['422'])
        ->toBe(['$ref' => '#/components/responses/ValidationFailed'])
        ->and($spec['paths']['/never/afterBinding/{article}']['get']['responses']['404'])
        ->toBe(['$ref' => '#/components/responses/NotFound'])
        ->and($spec['paths']['/ordinary/binding/{article}']['get']['responses']['404'])
        ->toBe(['$ref' => '#/components/responses/NotFound'])
        // A status only the throw supplies stays on its own operation.
        ->and($spec['paths']['/never/mapped']['get']['responses']['404'])
        ->toBe(['description' => 'Not found']);
})->with(['the never routes first' => [true], 'the ordinary routes first' => [false]]);

it('shares no response for a status only an undeclared throw supplies', function (): void {
    Route::get('/never/mapped', [NeverThrowFixtureController::class, 'mapped']);
    Route::get('/never/parenthesised', [NeverThrowFixtureController::class, 'parenthesised']);

    expect(generateSpec()['components']['responses'] ?? [])->toBe([]);
});

// endregion

// region Refused

it('refuses a lone throw it cannot map soundly, and says so', function (
    string $action,
    string $reason,
    array $keys = ['default'],
): void {
    expect(neverThrowResponseKeys($action))->toBe($keys);

    $notes = neverThrowNotes($this->logger);

    expect($notes)->toHaveCount(1)
        ->and($notes[0])->toContain(NeverThrowFixtureController::class . "::{$action}()")
        ->toContain($reason)
        ->toContain('@throws');
})->with([
    'a variable' => ['variable', 'not `new` of a named class'],
    'a method call' => ['factory', 'not `new` of a named class'],
    'a static factory' => ['staticFactory', 'not `new` of a named class'],
    'a call on the new instance' => ['fluent', 'not `new` of a named class'],
    'a coalesce' => ['coalesce', 'not `new` of a named class'],
    'a ternary' => ['ternary', 'not `new` of a named class'],
    'a class held in a variable' => ['dynamicClass', 'not `new` of a named class'],
    'an anonymous class' => ['anonymous', 'not `new` of a named class'],
    'new self' => ['newSelf', 'not `new` of a named class'],
    'new static' => ['newStatic', 'not `new` of a named class'],
    'new parent' => ['newParent', 'not `new` of a named class'],
    'a class that is not a Throwable' => ['notThrowable', 'is not an exception class'],
    'an unmapped subclass of a mapped exception' => ['unmappedSubclass', 'has no #[ExceptionResponse]'],
    'a class mapped by short name only' => ['shortNameConfigured', 'has no #[ExceptionResponse]'],
    'the bare HTTP exception' => ['bareHttpException', 'takes its status as a constructor argument'],
    'a mapped class whose status is an argument' => ['statusArgument', 'takes its status as a constructor argument'],
    'a status to a constructor of its own' => ['variableStatus', 'may serve as the status'],
    'a status by name' => ['variableStatusNamed', 'may serve as the status'],
    'unpacked arguments that may hold a status' => ['variableStatusUnpacked', 'may serve as the status'],
    'a status to an inherited constructor, mapped in config' => [
        'variableStatusInherited',
        'may serve as the status',
    ],
    'a status to an implementor of the HTTP exception interface' => [
        'interfaceStatus',
        'may serve as the status',
    ],
    'an argument to an untyped parameter' => ['interfaceStatusUntyped', 'may serve as the status'],
    // The 400 is the literal `response()->json(…, 400)` argument, read by the inline-JSON reader
    // as before; the mapped 422 is what must not appear.
    'a validation exception with a response' => [
        'validationWithResponse',
        'a response of its own',
        ['400', 'default'],
    ],
    'a mapped validation subclass with a response' => ['validationSubclassWithResponse', 'a response of its own'],
    'a validation exception with a named argument' => ['validationNamedArgument', 'a response of its own'],
    'a validation exception with unpacked arguments' => ['validationUnpacked', 'a response of its own'],
]);

it('says so once for an action behind several verbs and routes', function (): void {
    Route::match(['get', 'post', 'put'], '/never/variable', [NeverThrowFixtureController::class, 'variable']);
    Route::delete('/never/variable-again', [NeverThrowFixtureController::class, 'variable']);
    Route::get('/never/factory', [NeverThrowFixtureController::class, 'factory']);

    generateSpec();

    expect(neverThrowNotes($this->logger))->toHaveCount(2);
});

it('documents neither the parent\'s nor the rendered status of an unmapped subclass', function (): void {
    expect(neverThrowResponseKeys('unmappedSubclass'))->not->toContain('404', '418');
});

it('leaves a body that is not a lone throw as it was, without a note', function (string $action, array $keys): void {
    expect(neverThrowResponseKeys($action))->toBe($keys)
        ->and(neverThrowNotes($this->logger))->toBe([]);
})->with([
    'a statement after the throw' => ['thenStatement', ['default']],
    'a statement before the throw' => ['precededByCall', ['default']],
    'a comment, the throw, a statement' => ['commentThrowStatement', ['default']],
    'the throw, a comment, a statement' => ['throwCommentStatement', ['default']],
    // A two-node window with no-ops dropped would see a lone throw in each of these.
    'the throw, a commented empty statement, a statement' => ['throwEmptyStatementStatement', ['default']],
    'the throw, ten commented empty statements, a statement' => [
        'throwManyEmptyStatementsStatement',
        ['default'],
    ],
    'a commented empty statement, the throw, a statement' => ['emptyStatementThrowStatement', ['default']],
    'a statement, a comment, the throw' => ['statementCommentThrow', ['default']],
    'a conditional throw before another' => ['conditional', ['default']],
    'a throw inside try' => ['insideTry', ['default']],
    'a throw inside a block' => ['block', ['default']],
    'a declare before the throw' => ['declareThenThrow', ['default']],
    'abort() alone, which another contributor reads' => ['abortOnly', ['404', 'default']],
    'a return type that is not never' => ['notNever', ['200']],
    'never in the docblock only' => ['docblockNever', ['default']],
]);

it('leaves a never closure route as it was', function (): void {
    Route::get('/never/closure', static function (): never {
        throw new NotFoundHttpException();
    });

    expect(array_keys(generateSpec()['paths']['/never/closure']['get']['responses']))->toBe(['default'])
        ->and(neverThrowNotes($this->logger))->toBe([]);
});

// endregion

// region Lint

it('raises no finding for a throw the action did not declare', function (): void {
    $routes = [
        'implicit' => 'mapped',
        'declared' => 'declaredToo',
        'unmapped' => 'unmappedSubclass',
        'short' => 'shortNameConfigured',
        'variable' => 'variable',
    ];

    foreach ($routes as $segment => $action) {
        Route::get("/never/{$segment}", [NeverThrowFixtureController::class, $action]);
    }

    $findings = app(LintRunner::class)->run(new LintOptions(level: 'max', uriGlob: 'never/*'))->findings;
    $rulesOf = static function (string $segment) use ($findings): array {
        $rules = array_values(array_map(
            static fn(Finding $finding): string => $finding->ruleId,
            array_filter(
                $findings,
                static fn(Finding $finding): bool => ltrim((string) $finding->location->routeUri, '/')
                    === "never/{$segment}",
            ),
        ));
        sort($rules);

        return $rules;
    };

    expect(array_filter($findings, static fn(Finding $finding): bool => str_contains($finding->ruleId, 'throws.')))
        ->toBe([])
        // The implicit throw is linted exactly like the declared one.
        ->and($rulesOf('implicit'))->toBe($rulesOf('declared'))
        ->not->toBe([]);
});

it('keeps reporting a declared throw that has no mapping', function (): void {
    config()->set('openapi.exception_responses', []);
    app()->forgetScopedInstances();
    app()->instance(LoggerInterface::class, $this->logger);

    Route::get('/never/declaredShortName', [NeverThrowFixtureController::class, 'declaredShortName']);

    $findings = app(LintRunner::class)->run(new LintOptions(level: 'max', uriGlob: 'never/*'))->findings;

    expect(array_values(array_filter(
        $findings,
        static fn(Finding $finding): bool => $finding->ruleId === 'throws.unmapped',
    )))->toHaveCount(1)
        ->and($findings[0]->context['exception'] ?? ShortNameFixtureException::class)
        ->toBe(ShortNameFixtureException::class)
        // The declared path has already said so; the throw adds no second note.
        ->and(neverThrowNotes($this->logger))->toBe([]);
});

// endregion
