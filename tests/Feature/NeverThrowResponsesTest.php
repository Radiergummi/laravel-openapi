<?php

declare(strict_types=1);

namespace Radiergummi\OpenApi\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;
use Radiergummi\OpenApi\Lint\Finding;
use Radiergummi\OpenApi\Lint\LintOptions;
use Radiergummi\OpenApi\Lint\LintRunner;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\ShortNameFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrow\StatusArgumentFixtureException;
use Radiergummi\OpenApi\Tests\Fixtures\NeverThrowFixtureController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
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

it('uses the mapping entry as it stands for a declared throw', function (): void {
    Route::get('/never/mapped', [NeverThrowFixtureController::class, 'mapped']);
    Route::get('/never/attributed', [NeverThrowFixtureController::class, 'attributed']);

    $spec = generateSpec();

    expect($spec['paths']['/never/mapped']['get']['responses']['404'])
        ->toBe(['$ref' => '#/components/responses/NotFound'])
        ->and($spec['paths']['/never/mapped']['get']['responses']['default']['description'])
        ->toBe('The action never returns a successful response.')
        ->and($spec['paths']['/never/attributed']['get']['responses']['410']['description'])
        ->toBe('The resource is gone for good.');
});

it('adds nothing to a throw the action already declares', function (): void {
    Route::get('/never/declaredToo', [NeverThrowFixtureController::class, 'declaredToo']);
    Route::get('/never/mapped', [NeverThrowFixtureController::class, 'mapped']);

    $paths = generateSpec()['paths'];

    expect($paths['/never/declaredToo']['get']['responses'])
        ->toBe($paths['/never/mapped']['get']['responses'])
        ->and(neverThrowNotes($this->logger))->toBe([]);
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
